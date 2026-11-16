# M2a — Payment gateway core: contract, registry, fake adapter, migration 009, `startAttempt` (TASK 9.1) Implementation Plan

> **Cho agent thực thi:** vertical slice TDD (skill `tdd`): một test đỏ → code tối thiểu → xanh → slice kế. Writer dự kiến là Claude Code (native, không sub-agent) giống M1a–c; review độc lập bằng sub-agent model khác cuối batch trước commit C1 — **chưa qua Codex** (hết quota), ghi rõ trong HANDOFF. Docker/DB/PHPUnit/Git mỗi lần cần duyệt riêng (`AGENTS.md` 6.2). **Batch này có 6 quyết định (D1–D6) ảnh hưởng phạm vi/schema — đọc mục "Quyết định cần người dùng duyệt" TRƯỚC khi cho phép code**, khác M1a–c (ít quyết định hơn, không có migration mới/namespace mới).

**Goal:** Nền tảng thanh toán: hợp đồng `PaymentGateway` dùng chung cho mọi provider thật (VNPay/MoMo ở M3/M4) và provider giả (`FakeGateway`, chỉ dev/test); `PaymentGatewayRegistry` chọn gateway theo provider + môi trường; migration 009 mở CHECK provider cho `fake` + thêm bất biến "tối đa một attempt đang xử lý/booking" (`active_booking_id`, đã ghi trong `database-design.md` nhưng chưa migrate); `PaymentService::startAttempt()` tạo attempt thanh toán từ một booking `pending_payment` với 3 lớp chặn không cho `fake` lọt vào production.

**Architecture:** `App\Contracts\PaymentGateway` là interface thuần (không phụ thuộc DB/HTTP) + các value object bất biến (`PaymentRequest`, `CreateResult`, `VerifiedNotification`, `PaymentQuery`, `QueryResult`, `NotificationOutcome`, `GatewayAckResponse`) dưới `App\Contracts\Payment\`. `FakeGateway` (namespace `App\Services\Payment\`) implement interface này bằng HMAC-SHA256 nội bộ, **không chạm DB** — mọi việc đọc/ghi `payment_transactions` thuộc về `PaymentService`, gateway chỉ nói chuyện với "thế giới ngoài" (hoặc trong trường hợp fake, giả lập thế giới ngoài bằng chữ ký). `PaymentGatewayRegistry` là factory duy nhất tạo gateway, nhận danh sách provider được phép ở môi trường hiện tại (lọc từ `config/payment.php`) và **từ chối khởi tạo (fail-closed)** nếu production liệt kê `fake`. `PaymentService::startAttempt()` theo khuôn `BookingService`: tx ngắn mở (khóa showtime → booking, đúng thứ tự `database-design.md` dòng 128) tạo attempt `creating` + hoàn tất `IdempotencyClaim` cùng commit, rồi gọi `gateway->createPayment()` **ngoài** transaction (gọi "thế giới ngoài" không được giữ khóa DB), rồi tx ngắn thứ hai cập nhật `pending`/`failed`/`unknown` — **có điều kiện** (chỉ khi attempt còn `creating`, để không đè lên nếu IPN đã vượt — áp dụng dù IPN chưa có trong batch này, chuẩn bị sẵn cho M2b).

**Tech Stack:** PHP 8.4 MVC thuần, PDO MySQL 8.4 InnoDB, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (DB `cinema_booking_test`). Không HTTP/route trong batch này (xem D1).

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục "M2 — Payment core..." (dòng 273–298, đặc biệt dòng 278–287 Interfaces, dòng 289 Migration, dòng 291–294 Test bắt buộc); `docs/requirements.md` Q7 (dòng 206); `docs/database-design.md` mục 5 (dictionary `payment_transactions`/`refunds`, dòng 102/105/112); `docs/integration-plan.md` P01–P21 (dòng 93–117); `TASKS.md` 9.1. Nền: `BookingService`/`BookingException` (khuôn transaction/lock-order), `IdempotencyService` (F1a), `TokenVault` (F1c, mã hóa `payment_url_ciphertext`), migration 007 (khuôn generated column + UQ).

**Nền:** HEAD hiện tại = `19ce231` (M1c đóng, tip `feature/m1c-checkout-ui`). Branch mới `feature/m2a-payment-gateway-core` tách từ HEAD hiện tại. **Có migration mới** (009) — áp dụng CHỈ trên `cinema_booking_test` (verify stack), không chạm DB dev.

## Global Constraints

- **Không HTTP/route nào trong batch này** (D1) — `startAttempt` chỉ gọi trực tiếp qua PHPUnit, không qua `routes/web.php`/Controller. Production guard "lớp 2" (route) chưa có gì để bảo vệ ở batch này — ghi rõ là rủi ro đã biết, không giả vờ đã làm.
- **Không gọi gateway bên trong transaction DB** — mọi lệnh gọi `PaymentGateway` nằm NGOÀI `beginTransaction()/commit()`. Vi phạm là lỗi thiết kế nghiêm trọng (giữ khóa showtime/booking trong lúc chờ I/O ngoài, dù `FakeGateway` không có I/O thật).
- **Payment URL không lưu plaintext** — `payment_url_ciphertext` qua `TokenVault::encrypt()`, không log URL/chữ ký thật (khuôn F1c `LogLeakTest`).
- **Giá/tiền chỉ đọc từ `bookings.total_vnd` dưới khóa** — không nhận `amount`/`amount_vnd` từ caller của `startAttempt`.
- Thời gian JSON (nếu cần trong test helper): `YYYY-MM-DDTHH:MM:SS.uuuuuuZ` (khuôn M1). Comment tiếng Việt, tên tiếng Anh, PSR-12, không dependency mới, LF.
- Không sửa `BookingService`/`BookingController`/`routes/web.php` — batch này chỉ thêm namespace mới (`App\Contracts`, `App\Services\Payment`) + 1 Model mới + 1 migration + 1 config file.

## Quyết định cần người dùng duyệt

| # | Quyết định | Lý do |
|---|---|---|
| D1 | **M2a không có HTTP** (không `POST /api/bookings/pay`, không `GET /payments/fake/pay`, không `POST /api/payments/fake/ipn`). `startAttempt()` test trực tiếp qua PHPUnit. Lớp chặn "route không đăng ký `fake` ở production" (lớp 2/3) **chưa áp dụng được** vì chưa có route — ghi vào rủi ro, không viết test giả. | TASKS 9.1 chỉ liệt "contract + registry + FakeGateway + migration 009 + startAttempt + production guard 3 lớp" — không có "API"/"route" như dòng 8.1 (M1a) từng ghi rõ "+ API booking". `applyVerified` (xử lý IPN thật) là M2b — route IPN không có việc để làm nếu viết ở M2a sẽ phải viết lại. |
| D2 | **Migration 009 làm 2 việc khác nhau cùng lúc**, không chỉ việc Q7 nêu: (1) nới `ck_payment_transactions_provider`/thêm `ck_refunds_provider` cho `fake` (đúng Q7); (2) **thêm cột generated `active_booking_id` + `UQ(active_booking_id)`** trên `payment_transactions` — bất biến đã ghi ở `database-design.md` dòng 112 ("Tối đa một attempt đang xử lý mỗi booking") nhưng **chưa có migration nào tạo** (migration 004 không có cột này). `startAttempt()` cần UQ này làm lớp chặn cuối dưới DB. Không có migration số khác dành riêng cho nó trong roadmap (dòng 390 chỉ liệt 008, 009, 010-nếu-cần-M7). | Không migrate `active_booking_id` thì `startAttempt()` không có bất biến DB chống hai attempt active cùng booking (chỉ còn kiểm tra ở tầng app, có thể thua race). Gộp vào 009 vì cùng bảng, cùng batch cần, không có số migration khác được dành cho nó. |
| D3 | Cấu trúc `App\Contracts\PaymentGateway` (interface, không phụ thuộc DB/HTTP) + `App\Contracts\Payment\*` (7 value object/exception, xem Task 2) + `App\Services\Payment\*` (`FakeGateway`, `PaymentGatewayRegistry`, `PaymentService`, `PaymentException`) — namespace **mới**, theo đúng tên roadmap đã chỉ định (`App\Contracts\PaymentGateway`). | Roadmap gọi tên class này tường minh; giữ đúng để khớp tài liệu, tránh đặt tên khác rồi phải đổi lại khi M2b/M3/M4 implement thêm gateway thật. |
| D4 | `PaymentGateway::query()` nhận value object `App\Contracts\Payment\PaymentQuery` (các field cần để hỏi provider: `merchantRef`, `provider`, `merchantAccountCode`, `gatewayTransactionId`, `providerCreatedAtRaw`) — **không** nhận trực tiếp Model `PaymentTransaction`/mảng DB như câu chữ roadmap dòng 278 ("`query(PaymentTransaction): QueryResult`"). `FakeGateway::query()` luôn trả `QueryResult(status: 'not_found')` — fake không có sổ cái ngoài để hỏi lại, đây là hành vi **có chủ đích**, không phải việc chưa làm (dùng thật ở M2d khi `bin/reconcile-payments.php` gọi query cho VNPay/MoMo thật). | Gateway (tầng hạ tầng) không nên phụ thuộc `App\Models`/service tầng trên — truyền Model vào vi phạm hướng phụ thuộc. Tên lớp value object khác chữ roadmap một chút nhưng hành vi tương đương; ghi vào Self-review. |
| D5 | `config/payment.php` mới: `enabled_providers` đọc từ `CINEMA_PAYMENT_PROVIDERS` (mặc định `'fake'` nếu rỗng — môi trường dev/test chưa set biến này); `fake.secret` đọc từ `CINEMA_PAYMENT_FAKE_SECRET` (mặc định một chuỗi rõ ràng không phải bí mật thật, vì fake không nhận tiền thật); `fake.merchant_account_code = 'FAKE'`, `fake.protocol_version = 'fake-v1'` (hằng, không qua env). `PaymentGatewayRegistry` nhận `(array $enabledProviders, string $appEnv)` ở constructor; constructor **throw ngay** (RuntimeException, boot fail-closed) nếu `$appEnv === 'production' && in_array('fake', $enabledProviders)`. | Tách biệt "cấu hình liệt kê gì" (file + env) và "môi trường có cho phép không" (registry) để guard không phụ thuộc đọc đúng biến môi trường production — kể cả ai đó lỡ set `CINEMA_PAYMENT_PROVIDERS=fake` trên production, registry crash ngay lúc boot thay vì âm thầm phục vụ. |
| D6 | `PaymentTransaction` Model (TASKS 9.9, làm cùng M2a) chỉ có `insertCreating()`, `lockByPublicCode()`, `lockActiveByBookingId()`, `markPending()`, `markFailed()`, `markUnknown()`, `findById()` — đủ cho `startAttempt()`. **Không** làm `applyVerified`/confirm-related methods (đó là M2b, cùng `PaymentNotification` Model). | Giữ đúng "Model theo consumer" — chỉ viết method có người gọi thật trong batch này, không đoán trước API của M2b. |

## Review Focus

1. **Gọi gateway trong transaction DB** — `startAttempt()` phải commit tx đầu (tạo `creating`) TRƯỚC khi gọi `$gateway->createPayment()`, và mở tx thứ hai (cập nhật `pending`) SAU khi gateway trả lời — không bao giờ có `createPayment()` nằm giữa `beginTransaction()`/`commit()`. Test: `testCreatePaymentCallIsOutsideAnyTransaction` (Task 4, dùng PDO đếm transaction lồng/instrumented).
2. **Hai attempt active cùng booking (race)** — hai `startAttempt()` đồng thời trên cùng booking phải chỉ một thành công, một bị từ chối rõ ràng (không phải lỗi 23000 trần). **SỬA sau review độc lập:** chốt tuần tự hóa THẬT là khóa `showtimes` (cả hai worker cùng chờ đúng hàng đó — coordinator xác nhận), không phải khóa `bookings` như mô tả gốc ghi — khóa booking không bao giờ bị tranh trong kịch bản này vì worker thứ hai đã bị khóa showtime chặn lại trước đó. UQ `active_booking_id` vẫn không có đường chạm tới qua `startAttempt()` (pre-check luôn thấy đúng trạng thái nhờ khóa showtime), nhưng đã thêm `catch` dịch 23000 trên UQ đó sang `ATTEMPT_IN_PROGRESS` làm lớp phòng hờ cho code ghi khác trong tương lai không qua khóa showtime. Test: `testConcurrentStartAttemptOnlyOneSucceeds` (2 connection thật, khuôn B01/P07).
3. **`fake` lọt vào production qua bất kỳ đường nào** — registry từ chối tạo, boot crash nếu config production liệt kê `fake`, `startAttempt` tự từ chối trước khi ghi. **Đính chính sau review:** lớp 1 (registry) và lớp 3 (`startAttempt`) đọc CÙNG danh sách `enabledProviders` đã tính ở registry — độc lập với bug trong `forProvider()`, nhưng KHÔNG độc lập với bug khiến chính danh sách đó tính sai (ví dụ `appEnv` lệch chuỗi). Ghi rõ trong code (docblock `PaymentService::startAttempt`), không còn gọi "3 lớp hoàn toàn độc lập". Test: `testRegistryRefusesFakeInProduction`, `testBootFailsWhenProductionConfigListsFake`, `testStartAttemptRejectsFakeProviderInProduction` (Task 3–4).
4. **Chữ ký `FakeGateway` sai bị từ chối trước khi đổi gì** — `verifyNotification()` với `sig` sai phải ném `InvalidSignature` mà không đọc tiếp payload như đã xác thực. Test: `testVerifyNotificationRejectsTamperedSignature` (Task 2).
5. **Còn dưới 120 giây thì không mở cổng** (D2 roadmap, khác D2 của plan này) — `startAttempt()` trên booking còn < 120s tới `expires_at` phải từ chối, không tạo attempt. Test: `testStartAttemptRejectsWhenLessThan120SecondsRemaining` (Task 4).

---

## Manifest (C1 = 24 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `database/migrations/2026_11_16_009_payment_provider_fake.up.sql` | A | 1 |
| 2 | `database/migrations/2026_11_16_009_payment_provider_fake.down.sql` | A | 1 |
| 3 | `docs/database-design.md` | M | 1 |
| 4 | `tests/Integration/Database/PaymentProviderFakeMigrationTest.php` | A | 1 (đổi vị trí lúc code — khuôn `HoldActiveSessionMigrationTest`/`IdempotencyLeaseTokenMigrationTest` đã ở `tests/Integration/Database/`, không phải `tests/Integration/Payment/`) |
| 5 | `app/Contracts/PaymentGateway.php` | A | 2 |
| 6 | `app/Contracts/Payment/PaymentRequest.php` | A | 2 |
| 7 | `app/Contracts/Payment/CreateResult.php` | A | 2 |
| 8 | `app/Contracts/Payment/VerifiedNotification.php` | A | 2 |
| 9 | `app/Contracts/Payment/PaymentQuery.php` | A | 2 |
| 10 | `app/Contracts/Payment/QueryResult.php` | A | 2 |
| 11 | `app/Contracts/Payment/NotificationOutcome.php` | A | 2 |
| 12 | `app/Contracts/Payment/GatewayAckResponse.php` | A | 2 |
| 13 | `app/Contracts/Payment/InvalidSignature.php` | A | 2 |
| 14 | `app/Contracts/Payment/UnsupportedProvider.php` | A | 2–3 |
| 15 | `app/Services/Payment/FakeGateway.php` | A | 2 |
| 16 | `tests/Unit/Payment/FakeGatewayTest.php` | A | 2 |
| 17 | `config/payment.php` | A | 3 |
| 18 | `config/app.php` | M | 3 |
| 19 | `app/Services/Payment/PaymentGatewayRegistry.php` | A | 3 |
| 20 | `tests/Unit/Payment/PaymentGatewayRegistryTest.php` | A | 3 |
| 21 | `app/Models/PaymentTransaction.php` | A | 4 |
| 22 | `app/Services/Payment/PaymentException.php` | A | 4 |
| 23 | `app/Services/Payment/PaymentService.php` | A | 4 |
| 24 | `tests/Integration/Payment/PaymentServiceStartAttemptTest.php` | A | 4 |
| 25 | `tests/Support/payment_worker.php` | A | 4 (phát hiện lúc code — race test B01/P07 cần worker CLI riêng process, khuôn `tests/Support/booking_worker.php`, không nằm trong manifest gốc) |
| 26 | `tests/Integration/Hold/HoldFixtureTrait.php` | M | 1/4 (phát hiện lúc code — `payment_transactions` phải vào `BASELINE_TABLES` + `deleteOwned()` để fixture Booking/Hold không để lại dòng mồ côi hoặc vướng FK khi xóa `bookings`) |
| 27 | `tests/Integration/Database/Wave4Test.php` | M | 1 (phát hiện lúc code — 6 ca test UQ cũ tạo 2 `payment_transactions` `pending` cùng booking để kiểm UQ KHÁC; va UQ `active_booking_id` mới, đổi 1 trong 2 dòng mỗi ca sang `failed` để không còn là attempt active) |
| — | `docs/plans/2026-11-16-m2a-payment-gateway-core.md` | A | plan |

**27 path thật (23 A + 4 M) + plan, khác 24 path dự kiến ban đầu — 4 chênh lệch đã ghi rõ ở trên, không âm thầm đổi phạm vi.** Ngoài 27 path này ⇒ dừng, hỏi người dùng. Không sửa `BookingService`/`BookingController`/`routes/web.php`/migration cũ (001–008).

---

### Task 1: Migration 009 (schema) + cập nhật `database-design.md`

**Files:** Modify 3; Create 1, 2, 4.

**Interfaces (Produces):**
- `docs/database-design.md` dòng 102 (`payment_transactions`): đổi `provider momo/vnpay` → `provider momo/vnpay/fake (fake chỉ dev/test)`; thêm cột `active_booking_id BIGINT UNSIGNED GENERATED (NULL khi không active)` vào danh sách cột; thêm `UQ(active_booking_id)` vào ô ràng buộc.
- Dòng 105 (`refunds`): đổi `provider` → `provider momo/vnpay/fake`; thêm `UQ... ` giữ nguyên, thêm vào cuối ô ràng buộc: `; CHECK provider ∈ {momo,vnpay,fake} (ck_refunds_provider, mới — 004 chưa có)`.
- Dòng 112 (đoạn văn `active_booking_id`): thêm câu cuối "Đã migrate ở `009_payment_provider_fake`."
- `2026_11_16_009_payment_provider_fake.up.sql`: (a) stored procedure preflight `payment_provider_fake_preflight()` — `SELECT COUNT(*) FROM refunds WHERE provider IS NULL OR provider NOT IN ('momo','vnpay')`, > 0 ⇒ `SIGNAL SQLSTATE '45000'`; `CALL` rồi `DROP PROCEDURE` ngay (khuôn migration 005 `add_rate_limit_unique_key`); (b) `ALTER TABLE payment_transactions DROP CHECK ck_payment_transactions_provider, ADD CONSTRAINT ck_payment_transactions_provider CHECK (provider IN ('momo','vnpay','fake'))`; (c) `ALTER TABLE refunds ADD CONSTRAINT ck_refunds_provider CHECK (provider IN ('momo','vnpay','fake'))`; (d) `ALTER TABLE payment_transactions ADD COLUMN active_booking_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status IN ('creating','pending','unknown'), booking_id, NULL)) STORED, ADD UNIQUE KEY uq_payment_transactions_active_booking (active_booking_id)` (khuôn chính xác migration 007 `active_session_id`; không đụng FK nào vì cột mới không trùng cột dẫn đầu của index nào đang có — không cần gỡ/tạo lại FK như 007 phải làm).
- `2026_11_16_009_payment_provider_fake.down.sql`: thứ tự ngược — (a) `ALTER TABLE payment_transactions DROP INDEX uq_payment_transactions_active_booking, DROP COLUMN active_booking_id`; (b) preflight down (`payment_provider_fake_down_preflight`) — còn `provider='fake'` ở `payment_transactions` HOẶC `refunds` ⇒ SIGNAL, dừng; (c) `ALTER TABLE refunds DROP CHECK ck_refunds_provider`; (d) `ALTER TABLE payment_transactions DROP CHECK ck_payment_transactions_provider, ADD CONSTRAINT ck_payment_transactions_provider CHECK (provider IN ('momo','vnpay'))`.

- [ ] **Step 1:** sửa `database-design.md` theo đúng 3 chỗ trên (không sửa gì khác).
- [ ] **Step 2 (đỏ): `PaymentMigrationTest`** (khuôn test migration F1a/F1d — chạy `bin/migrate.php` thật qua `Process`/`exec` trong container, hoặc gọi trực tiếp `CinemaBooking\Migrate\executeUp/executeDown` nếu đã có API tái dùng được — kiểm `bin/lib/migrate_safety.php` trước khi quyết định cách gọi, không viết lại executor):
  - `testUpAllowsFakeInPaymentsAndRefunds` — sau up, INSERT `payment_transactions.provider='fake'` và `refunds.provider='fake'` (fixture tối thiểu hợp lệ) đều thành công.
  - `testUpRejectsUnknownProviderInRefunds` — sau up, INSERT `refunds.provider='stripe'` ⇒ `PDOException` SQLSTATE `23000`, message chứa `ck_refunds_provider`.
  - `testUpPreflightStopsBeforeAnyAlter` — trước khi chạy up 009 (DB ở trạng thái đã có 001–008), chèn thẳng một dòng `refunds.provider='stripe'` bằng cách tạm nới CHECK test riêng (hoặc fixture ở tầng thấp hơn CHECK) rồi chạy up 009 ⇒ thất bại; xác nhận `ck_payment_transactions_provider` vẫn `('momo','vnpay')`, `ck_refunds_provider` không có trong `information_schema.CHECK_CONSTRAINTS`, version 009 không có trong `schema_migrations`.
  - `testActiveBookingIdUniqueAcrossActiveStatuses` — 2 attempt cùng `booking_id`, một `creating` một `pending` ⇒ INSERT thứ hai `PDOException` 23000 `uq_payment_transactions_active_booking`; đổi attempt đầu thành `succeeded` rồi insert attempt mới cùng booking `creating` ⇒ thành công (không nằm trong tập active).
  - `testDownRefusesWhenPaymentHasFake`, `testDownRefusesWhenRefundHasFake` — còn dòng `provider='fake'` ở bảng tương ứng ⇒ down thất bại rõ ràng, CHECK cũ không đổi.
  - `testDownRestoresOriginalConstraints` — dọn hết dòng `fake` trước, down thành công; `fake` bị CHECK chặn lại ở `payment_transactions`; `ck_refunds_provider` không còn trong `information_schema.CHECK_CONSTRAINTS`; cột `active_booking_id` không còn trong `information_schema.COLUMNS`.
- [ ] **Step 3:** viết 2 file `.sql`. **Step 4:** chạy up thật trên `cinema_booking_test` (đã duyệt Docker/DB riêng), xanh toàn bộ; chạy down rồi up lại (round-trip) xác nhận lặp được không sinh lỗi/index thừa (khuôn F1d `FreshDatabaseTest`/007 round-trip).

### Task 2: `PaymentGateway` contract + value objects + `FakeGateway`

**Files:** Create 5–16.

**Interfaces:**
- `App\Contracts\PaymentGateway` (interface): `provider(): string`; `createPayment(Payment\PaymentRequest $request): Payment\CreateResult`; `verifyNotification(array $query, array $body, string $rawBody): Payment\VerifiedNotification` (ném `Payment\InvalidSignature` TRƯỚC khi đọc amount/ref nếu `sig` sai); `query(Payment\PaymentQuery $query): Payment\QueryResult`; `acknowledge(Payment\NotificationOutcome $outcome): Payment\GatewayAckResponse`.
- `Payment\PaymentRequest` (readonly): `bookingId:int, merchantRef:string, amountVnd:int, description:string`.
- `Payment\CreateResult` (readonly): `redirectUrl:string, gatewayTransactionId:?string, rawSafe:array, outcome:string` (`'accepted'|'rejected'|'unknown'`).
- `Payment\VerifiedNotification` (readonly): `merchantRef:string, gatewayTransactionId:?string, amountVnd:int, outcome:string` (`'captured'|'failed'`), `eventKey:string` (32 byte binary), `providerPaidAt:?string, rawSafe:array`.
- `Payment\PaymentQuery` (readonly): `merchantRef:string, provider:string, merchantAccountCode:string, gatewayTransactionId:?string`.
- `Payment\QueryResult` (readonly): `status:string` (`'captured'|'pending'|'failed'|'not_found'|'unknown'`), `capturedAmountVnd:?int, rawSafe:array`.
- `Payment\NotificationOutcome` (readonly): `accepted:bool, reason:?string`.
- `Payment\GatewayAckResponse` (readonly): `statusCode:int, body:string, headers:array`.
- `Payment\InvalidSignature extends \RuntimeException`; `Payment\UnsupportedProvider extends \RuntimeException` (factory tĩnh `of(string $provider): self`).
- `App\Services\Payment\FakeGateway implements PaymentGateway`: constructor `(string $secret, string $merchantAccountCode = 'FAKE', string $protocolVersion = 'fake-v1')`.
  - `provider(): string` → `'fake'`.
  - `createPayment()`: `redirectUrl = '/payments/fake/pay?code=' . rawurlencode($merchantRef) . '&amount=' . $amountVnd . '&sig=' . $sig` với `$sig = hash_hmac('sha256', "{$merchantRef}|{$amountVnd}", $secret)`; `gatewayTransactionId = null`; `rawSafe = ['merchant_ref' => $merchantRef, 'amount_vnd' => $amountVnd]` (**không** chứa `$sig`); `outcome = 'accepted'` (fake không bao giờ reject ở bước tạo).
  - `verifyNotification()`: đọc `$body['merchant_ref']`, `$body['amount_vnd']`, `$body['result']` (`'success'|'fail'`), `$body['sig']`; tính `$expected = hash_hmac('sha256', "{merchant_ref}|{amount_vnd}|{result}", $secret)`; `hash_equals($expected, (string) ($body['sig'] ?? ''))` sai hoặc thiếu field bắt buộc ⇒ `throw InvalidSignature` NGAY (chưa đọc `$query`/`$rawBody` để quyết định gì khác); `eventKey = hash('sha256', "{merchant_ref}|{result}|{amount_vnd}", true)`; `outcome = $result === 'success' ? 'captured' : 'failed'`; `gatewayTransactionId = "{merchant_ref}-fake-tx"`.
  - `query()`: luôn `QueryResult(status: 'not_found', capturedAmountVnd: null, rawSafe: [])` (D4 — có chủ đích, docblock ghi rõ lý do).
  - `acknowledge()`: `GatewayAckResponse(200, json_encode(['ok' => $outcome->accepted]), ['Content-Type' => 'application/json'])`.

- [ ] **Step 1 (đỏ): `FakeGatewayTest`** (unit, không DB, không HTTP):
  - `testCreatePaymentReturnsRedirectUrlWithValidSignature` — `redirectUrl` chứa đúng `merchant_ref`/`amount`, `sig` khớp lại được bằng cùng công thức; `rawSafe` không có khoá `sig`.
  - `testVerifyNotificationAcceptsValidSignature` — body hợp lệ (`result=success`) ⇒ `outcome='captured'`, `eventKey` đúng 32 byte.
  - `testVerifyNotificationRejectsTamperedSignature` (Review Focus 4) — đổi 1 ký tự `amount_vnd` giữ `sig` cũ ⇒ `InvalidSignature`.
  - `testVerifyNotificationRejectsMissingFields` — thiếu `sig`/`merchant_ref` ⇒ `InvalidSignature` (không `TypeError`/warning).
  - `testQueryAlwaysReturnsNotFound` — xác nhận hành vi D4 có chủ đích, không phải lỗi quên code.
  - `testAcknowledgeEncodesOutcome` — `accepted=false` ⇒ body JSON `{"ok":false}`.
- [ ] **Step 2–4:** đỏ (class/interface chưa có) → viết toàn bộ Task 2 → xanh.

### Task 3: `PaymentGatewayRegistry` + `config/payment.php` + production guard (lớp 1)

**Files:** Create 17, 19, 20; Modify 18.

**Interfaces:**
- `config/payment.php`: trả `['enabled_providers' => array_values(array_filter(array_map('trim', explode(',', getenv('CINEMA_PAYMENT_PROVIDERS') ?: 'fake')))), 'fake' => ['secret' => getenv('CINEMA_PAYMENT_FAKE_SECRET') ?: 'fake-dev-secret-not-for-production', 'merchant_account_code' => 'FAKE', 'protocol_version' => 'fake-v1']]`.
- `config/app.php`: thêm `'payment' => require __DIR__ . '/payment.php'` (khuôn dòng `'permissions' => require ...` đã có).
- `App\Services\Payment\PaymentGatewayRegistry`: constructor `(array $enabledProviders, string $appEnv)` — `$appEnv === 'production' && in_array('fake', $enabledProviders, true)` ⇒ `throw new \RuntimeException('Cấu hình production không được liệt kê provider fake.')` NGAY (boot fail-closed, D5). `forProvider(string $provider): PaymentGateway` — `!in_array($provider, $this->enabledProviders, true)` ⇒ `throw UnsupportedProvider::of($provider)`; `'fake'` ⇒ `new FakeGateway(...)` (secret/merchant/protocol từ config truyền vào constructor registry, xem test); mọi provider khác (`momo`, `vnpay`, bất kỳ chuỗi khác) ⇒ `throw UnsupportedProvider::of($provider)` (chưa có adapter thật, M3/M4).

- [ ] **Step 1 (đỏ): `PaymentGatewayRegistryTest`** (unit, không DB):
  - `testForProviderFakeReturnsFakeGatewayInDevelopment` — `appEnv='development'`, `enabledProviders=['fake']` ⇒ `forProvider('fake')` trả instance `FakeGateway`, `->provider() === 'fake'`.
  - `testForProviderFakeThrowsWhenNotEnabled` — `enabledProviders=[]` (dù env không phải production) ⇒ `UnsupportedProvider`.
  - `testRegistryRefusesFakeInProduction` (Review Focus 3) — construct với `appEnv='production', enabledProviders=['fake']` ⇒ `\RuntimeException` ngay tại constructor, KHÔNG tới lúc gọi `forProvider`.
  - `testBootFailsWhenProductionConfigListsFake` — cùng ca trên, khẳng định rõ đây là "boot fail-closed" (message chứa "production"), không phải exception chung lẫn với lỗi khác — test riêng theo đúng tên roadmap để không lẫn với ca trên khi báo cáo.
  - `testUnimplementedProviderThrowsUnsupportedProvider` — `forProvider('momo')`/`forProvider('vnpay')` (đã "cho phép" trong `enabledProviders` giả định) vẫn `UnsupportedProvider` (chưa có adapter) — không crash, không trả `null`.
- [ ] **Step 2–4:** đỏ → viết → xanh.

### Task 4: `PaymentTransaction` Model + `PaymentService::startAttempt()`

**Files:** Create 21, 22, 23, 24.

**Interfaces:**
- `PaymentException` (khuôn `BookingException`): hằng `BOOKING_NOT_FOUND`, `BOOKING_NOT_PENDING`, `PAYMENT_WINDOW_TOO_SHORT`, `ATTEMPT_IN_PROGRESS`, `PROVIDER_NOT_ALLOWED`, `INCONSISTENT_STATE`, `CALLER_TRANSACTION`, `COMMIT_OUTCOME_UNKNOWN`, `TRANSACTION_CLOSE_FAILED`, `ROLLBACK_FAILED`; `of()`, `reason()`, `isClientError()` (client error = 4 hằng nghiệp vụ đầu), `context()`.
- `App\Models\PaymentTransaction`: `insertCreating(array $row): int` (các cột NOT NULL của bảng — `publicCode, bookingId, provider, merchantAccountCode, protocolVersion, merchantRef, amountVnd, requestId, encryptionKeyId, now`; `status` cố định `'creating'`); `lockActiveByBookingId(int $bookingId): ?array` (`SELECT ... WHERE booking_id = ? AND active_booking_id IS NOT NULL FOR UPDATE` — đọc trước khi insert để trả lỗi `ATTEMPT_IN_PROGRESS` rõ ràng, UQ là lớp chặn cuối nếu race); `markPending(int $id, string $redirectUrlCiphertext, string $keyId, ?string $gatewayTransactionId, string $now): int` (điều kiện `WHERE id = ? AND status = 'creating'` — Review Focus 1 phần "chưa bị callback vượt"); `markFailed(int $id, string $now): int` (cùng điều kiện `status='creating'`); `markUnknown(int $id, string $now): int` (cùng điều kiện); `findById(int $id): ?array`.
- `PaymentService::startAttempt(string $bookingCode, string $provider, ?int $userId, int $sessionId, ?IdempotencyClaim $claim = null): array{outcome:string, paymentCode:string, redirectUrl:?string, status:string}`:
  1. (Trước transaction) Kiểm `$provider` thuộc danh sách được phép của registry đã tiêm vào service — sai ⇒ `throw PaymentException::of(PROVIDER_NOT_ALLOWED, ...)` (lớp chặn thứ ba, D1/Review Focus 3) — **không** mở transaction nếu sai ngay từ đây.
  2. Tx ngắn 1 (khuôn `BookingService::transaction`, isolation READ COMMITTED): khóa showtime của booking (đọc `booking.showtime_id` không khóa trước để biết showtime nào, giống `createFromHold` đọc `$pre` trước) → `lockOnSaleShowtime()` → `Booking::lockByPublicCode()`; booking null hoặc không thuộc `$userId`/`$sessionId` (dùng `BookingAccessPolicy::canAccess`) ⇒ `BOOKING_NOT_FOUND`; `status !== 'pending_payment'` ⇒ `BOOKING_NOT_PENDING`; `expires_at - now < 120s` ⇒ `PAYMENT_WINDOW_TOO_SHORT` (Review Focus 5); `PaymentTransaction::lockActiveByBookingId()` trả dòng ⇒ `ATTEMPT_IN_PROGRESS` (Review Focus 2 phần pre-check; UQ bắt phần race thật). Qua hết: `insertCreating()` (sinh `merchantRef` = `bin2hex(random_bytes(24))`, `requestId` tương tự, `encryptionKeyId` = `TokenVault::activeKeyId()`); `IdempotencyService::complete($tx, $claim->id, $claim->leaseToken, 'payment_transaction', $attemptId, 201)` **nếu** `$claim !== null` (optional — chưa có controller gọi trong batch này, test cả hai nhánh). Commit.
  3. **Ngoài transaction**: `$gateway = $this->registry->forProvider($provider)`; `try { $result = $gateway->createPayment(new PaymentRequest(...)) } catch (Throwable) { $result = null /* coi như unknown */ }` (Review Focus 1 — không bắt gateway timeout bằng cách giữ transaction mở).
  4. Tx ngắn 2: nếu `$result === null` hoặc `$result->outcome === 'unknown'` ⇒ `PaymentTransaction::markUnknown()`; `$result->outcome === 'rejected'` ⇒ `markFailed()`; `'accepted'` ⇒ mã hóa `redirectUrl` bằng `TokenVault::encrypt()`, `markPending()` với `gatewayTransactionId`. Mỗi nhánh `UPDATE ... WHERE status='creating'` trả `0` dòng (đã bị callback vượt — chưa thể xảy ra ở batch này vì chưa có IPN, nhưng code phải đúng ngay) ⇒ không ghi đè, trả theo trạng thái THẬT đọc lại (`findById`), không coi là lỗi.
  5. Trả `outcome` tương ứng (`'pending'|'failed'|'unknown'`), `paymentCode` (public_code), `redirectUrl` (chỉ khi `pending`), `status`.

- [ ] **Step 1 (đỏ): `PaymentServiceStartAttemptTest`** (integration, MySQL thật, khuôn `BookingServiceTest`/fixture `HoldFixtureTrait`+`BookingFixtureTrait`, cần fixture mới `seedPendingBooking()`/dùng lại `makeCustomer()`+tạo booking `pending_payment` qua `BookingService` thật):
  - `testStartAttemptCreatesPendingWithRedirectUrl` — provider `fake`, booking hợp lệ ⇒ `outcome='pending'`, `redirectUrl` không rỗng, DB: 1 dòng `payment_transactions` `status='pending'`, `payment_url_ciphertext` không rỗng và **không** chứa chuỗi URL plaintext (giải mã lại bằng `TokenVault::decrypt` mới khớp).
  - `testCreatePaymentCallIsOutsideAnyTransaction` (Review Focus 1) — PDO instrumented (khuôn `SessionCountingPdo`) đếm `beginTransaction()`/`commit()` quanh thời điểm gọi gateway (dùng `FakeGateway` giả lập ghi lại "đang trong transaction?" tại thời điểm `createPayment()` chạy — kiểm `$pdo->inTransaction() === false` ngay trong một `PaymentGateway` test double thay `FakeGateway` thật, khai báo trong file test).
  - `testConcurrentStartAttemptOnlyOneSucceeds` (Review Focus 2) — 2 connection PDO riêng, cùng `startAttempt` cùng booking cùng lúc (khuôn B01/P07 race test), đúng 1 `creating`→`pending`, 1 bị `ATTEMPT_IN_PROGRESS` (pre-check) hoặc lỗi UQ chuyển thành `ATTEMPT_IN_PROGRESS` ở tầng service (nếu cả hai qua được pre-check do race sát — service bắt `PDOException` 23000 trên UQ và dịch sang `ATTEMPT_IN_PROGRESS`, không để lộ 23000 trần).
  - `testStartAttemptRejectsWhenLessThan120SecondsRemaining` (Review Focus 5) — booking `expires_at` còn 90s ⇒ `PAYMENT_WINDOW_TOO_SHORT`, 0 dòng `payment_transactions` mới.
  - `testStartAttemptRejectsBookingNotPending` — booking `confirmed`/`cancelled`/`expired` ⇒ `BOOKING_NOT_PENDING`.
  - `testStartAttemptRejectsForeignSessionOrUser` — session/user khác ⇒ `BOOKING_NOT_FOUND` (không lộ tồn tại đơn người khác, khuôn `BookingAccessPolicy`).
  - `testStartAttemptRejectsFakeProviderInProduction` (Review Focus 3) — `PaymentService` dựng với registry `appEnv='production'` (không có `fake` trong `enabledProviders`) ⇒ gọi `startAttempt(..., provider: 'fake', ...)` ném `PROVIDER_NOT_ALLOWED` **trước khi mở transaction** (đếm `payment_transactions` trước/sau bằng nhau, không cần instrumented PDO — so sánh số dòng).
  - `testGatewayUnknownOutcomeMarksAttemptUnknown` — test double gateway trả `CreateResult(outcome:'unknown', ...)` ⇒ attempt `status='unknown'`, `outcome` trả về `'unknown'`.
  - `testGatewayExceptionDuringCreatePaymentMarksAttemptUnknown` — test double gateway `throw` khi `createPayment()` ⇒ vẫn `markUnknown()` thành công (không crash, không để attempt kẹt `creating`).
  - `testIdempotencyClaimOptionalBothBranchesWork` — gọi 1 lần với `$claim=null`, 1 lần (booking khác) với `$claim` thật từ `IdempotencyService::claim()` — cả hai tạo attempt bình thường; nhánh có `$claim` xác nhận `idempotency_keys.status='completed'` sau commit tx 1 (trước cả khi gọi gateway).
- [ ] **Step 2–4:** đỏ → viết Model + Service + Exception → xanh + regression `tests/Integration/Booking/`, `tests/Integration/Hold/` (không đổi nhưng `BookingAccessPolicy` dùng lại, chạy lại để chắc không vỡ).

---

## Verification (mỗi dòng = một runtime xin duyệt riêng trong lượt)

| # | Việc | Đạt khi |
|---|---|---|
| G1 | Git chỉ đọc + tạo branch `feature/m2a-payment-gateway-core` từ HEAD hiện tại = `19ce231` | HEAD đúng, status = baseline hiện có |
| V1 | Mỗi Task: `php -l` file đổi + PHPUnit file test của Task (đỏ rồi xanh) trong container `app` verify stack, env `CINEMA_VERIFY_SERVER_UUID` như M1 | đỏ đúng lý do; xanh `OK`, 0 skipped/warning/risky |
| V2 | Task 1: round-trip up→down→up trên `cinema_booking_test`, không sinh index/procedure thừa (kiểm `information_schema.ROUTINES`/`CHECK_CONSTRAINTS` sau mỗi bước) | sạch |
| V3 | Regression sau Task 4: `tests/Integration/Booking/`, `tests/Integration/Hold/`, `tests/Unit/` | `OK` |
| V4 | Hash host = container cho 27 path (kể cả 2 file migration `.sql`) | khớp |
| V5 | Full suite mặc định 2 lần (`phpunit.xml`) | cùng số test/assertion, exit 0; số test ≥ mốc M1c (1862) + test mới |
| G2 | Git chỉ đọc: status = baseline + manifest, R1 = blob 27 path + plan | đúng |
| G3 | Sau sub-agent review PASS (không HIGH/MEDIUM mở) + người dùng duyệt: C1 (27 path), C2 (TASKS 9.1 + phần 9.9, HANDOFF) | blob = R1/R2 |

Không migration/seed trên DB dev. Không lifecycle stack dùng chung/dev. Không `docker compose down -v`.

## Chưa kiểm / rủi ro còn lại

- **D1 (không HTTP):** lớp chặn "route không đăng ký `fake` ở production" chưa có route nào để bảo vệ — khi M2b/M2d thêm `/payments/fake/*`, phải viết lại test `testFakeRoutesNotRegisteredInProduction` tại đó, không coi batch này đã làm xong "3 lớp" theo nghĩa HTTP.
- `PaymentGateway::query()` (D4) với `FakeGateway` luôn `not_found` — chưa test nghĩa thật của query (chỉ có ý nghĩa khi VNPay/MoMo thật ở M3/M4, hoặc khi M2d dùng cho reconcile — `bin/reconcile-payments.php` chưa viết).
- `startAttempt()` chưa có cách gọi từ HTTP (không `POST /api/bookings/pay`) — M2b/M2d phải thêm Controller gọi đúng chữ ký này, kèm `IdempotencyClaim` thật từ request.
- Chưa có test golden-vector cho VNPay/MoMo (P06) — ngoài phạm vi M2a, chờ M3/M4.
- `acknowledge()` của `FakeGateway` chưa có nơi gọi thật (không route) — chỉ test đơn vị hình dạng trả về.
- Một số test race (`testConcurrentStartAttemptOnlyOneSucceeds`) cần 2 connection PDO riêng trong cùng test — nếu verify stack không cho `performance_schema`/đủ connection, cần fallback (xem cách H01/H02/H10 đã làm ở Hold).
- **Attempt kẹt `creating` nếu tx2 (`applyCreateResult`) tự lỗi** (review độc lập phát hiện, không sửa ở M2a) — nếu bản thân tx2 lỗi (`TokenVault::encrypt` ném, DB lỗi tạm, `COMMIT_OUTCOME_UNKNOWN`, crash giữa hai tx) thì attempt ở lại `creating` vô thời hạn; UQ + pre-check sẽ từ chối mọi lần thử lại trên booking đó bằng `ATTEMPT_IN_PROGRESS` tới khi booking hết hạn. Không có tiền bị mất (khách chưa từng nhận `redirectUrl`). **M2d (reconcile) phải coi `creating` quá tuổi là `unknown` khi quét lại** — ghi vào `bin/reconcile-payments.php` khi viết batch đó.
- Migration 009 up chỉ test đường "state sau up" qua PHPUnit (khuôn `HoldActiveSessionMigrationTest`/`IdempotencyLeaseTokenMigrationTest` — không file nào trong 2 file đó chạy migration qua PHPUnit). Đường preflight-từ-chối (cả 2 nhánh: `refunds.provider` lạ, và attempt trùng active — thêm sau review độc lập) chỉ được xác minh bằng runtime thủ công (`docker exec ... bin/migrate.php up/down`), ghi lại trong HANDOFF — đúng cách đã làm cho F1d/007/008, không phải thiếu sót riêng của batch này.

## Self-review

- **Spec coverage:** TASKS 9.1 liệt 6 mục — Task 1 (migration + database-design.md), Task 2 (contract + FakeGateway), Task 3 (registry + production guard lớp 1 qua config), Task 4 (startAttempt + production guard lớp 3) phủ đủ 5/6 mục rõ ràng; mục còn lại ("production guard 3 lớp" theo nghĩa route — lớp 2) được ghi nhận là chưa áp dụng được (D1), không bỏ sót âm thầm.
- **Type consistency:** `startAttempt` nhận `?IdempotencyClaim $claim = null` làm tham số CUỐI ngay từ đầu (không như M1a→M1b→M1c phải đổi chữ ký nhiều lần) — vì đây là batch đầu tiên của `PaymentService`, không có lời gọi cũ cần giữ tương thích.
- **Proportion:** không viết lại transaction-wrapper/commit-outcome-unknown pattern — copy nguyên khuôn `BookingService::transaction()` (đổi tên exception), không tạo abstraction `AbstractTransactionalService` dùng chung mới (2 class độc lập ở quy mô này vẫn hợp lý, tránh trừu tượng hoá sớm khi chỉ có 2 consumer).
- **Khác biệt với câu chữ roadmap đã ghi rõ (D4):** `query(PaymentQuery)` thay `query(PaymentTransaction)` — lý do hướng phụ thuộc, không phải sơ suất.
- **Khác biệt với thuật toán Task 4 đã viết trong plan (phát hiện lúc code, không phải lỗi):** bước khóa showtime dùng `Showtime::lockById()` (chỉ khóa, không validate lại trạng thái/cửa sổ bán) thay vì khuôn `lockOnSaleShowtime()` của `BookingService` như mô tả — một booking `pending_payment` chỉ tồn tại từ suất đã publish (không còn `draft` nên không bị hủy) và cửa sổ bán đã chốt vào `expires_at` lúc tạo đơn, nên không có gì mới để kiểm lại; đã ghi thành comment tại chỗ gọi.
- **Sau review độc lập (Opus, context mới, đọc diff 28 path thật + plan):** 1 MEDIUM + 6 LOW. Đã sửa: (MEDIUM) preflight migration 009 up thiếu kiểm "booking có >1 attempt đang xử lý" trước ALTER cuối (thêm `active_booking_id`) — nếu dữ liệu cũ có vậy, ALTER sẽ fail giữa chừng và cả up lẫn down sau đó đều kẹt; đã thêm nhánh SIGNAL thứ hai vào đúng procedure, xác minh runtime (chèn 2 attempt active cùng booking, up bị chặn đúng tại preflight, dọn rồi up lại thành công). (LOW) `PaymentRequest::$bookingId` bị truyền `$attemptId` do nhầm biến — sửa truyền đúng `$bookingId` (chưa ai đọc field này trong batch này, nhưng M3/M4 sẽ dùng). (LOW) thêm `catch` dịch 23000 trên `uq_payment_transactions_active_booking` sang `ATTEMPT_IN_PROGRESS` (lớp phòng hờ, dù đường hiện tại không chạm tới do khóa showtime đã tuần tự hóa — xem Review Focus 2 đã sửa). (LOW) sửa 2 chỗ "3 lớp độc lập hoàn toàn"/"khóa booking là chốt race" thành đúng thực tế (chốt race là khóa showtime; lớp 1/3 dùng chung danh sách provider, không độc lập với bug trong chính danh sách đó). (LOW) viết lại `testIdempotencyClaimOptionalBothBranchesWork` thành 2 test rõ ràng hơn: không có claim ⇒ 0 dòng `idempotency_keys` mới; có claim ⇒ claim đã `completed` NGAY LÚC gateway đang chạy (đọc từ trong callback test double), không chỉ sau cùng. Không sửa (ghi rủi ro): attempt kẹt `creating` nếu tx2 tự lỗi — thuộc phạm vi reconcile M2d.
