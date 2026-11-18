# M5a1 — Outbox worker + email `booking_confirmed` (TASKS 10.1 phần 1, 10.4 phần OutboxMessage) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> Dòng trên là khuôn của skill `writing-plans`, không xác nhận runtime có skill `superpowers:*`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò (Q-M5-9, duyệt 18/11/2026):** Opus điều phối và soát; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Một writer working tree tại một thời điểm. Quyền Docker/DB/PHPUnit/Git chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). Làm TDD theo skill `tdd`: một test đỏ đúng lý do → code tối thiểu → xanh.
>
> **Trạng thái:** r1 18/11/2026 — chờ người dùng duyệt plan + manifest. Lượt lập plan chỉ đọc source và ghi duy nhất file này.

**Goal:** Outbox `booking_confirmed` do M2b ghi được một worker in-process claim có lease/fencing, dựng email tiếng Việt (HTML + text) từ dữ liệu đơn trong DB, gửi qua `Mailer` (bản giả trong test), retry theo backoff rồi `dead` — không đụng booking/vé/token.

**Architecture:** `OutboxMessage` (Model) giữ toàn bộ SQL claim/heartbeat/mark có fencing `locked_by` + `attempts`. `OutboxWorker` (service) claim mỗi message trong một transaction ngắn `FOR UPDATE SKIP LOCKED`, commit, rồi **ngoài transaction** giải mã payload, dựng email bằng `BookingConfirmedEmail` + view `app/Views/emails/*`, gia hạn lease, gửi, ghi kết quả bằng UPDATE có fencing. Không CLI, không compose, không dependency trong batch này (để M5a2).

**Tech Stack:** PHP 8.4 MVC thuần, PDO MySQL 8.4, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (DB `cinema_booking_test`). Không dependency mới.

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục M5 (dòng 300–316) + Review Focus 5; `docs/integration-plan.md` dòng 40, 139–140 (E01, E02); `docs/database-design.md` dòng 108, 285, 311; `docs/requirements.md` mục 7 Q8, Q10; `TASKS.md` 10.1, 10.4. Quyết định Q-M5-1…Q-M5-9 đã duyệt 18/11/2026 (HANDOFF phiên kế). Đường dẫn/dòng là snapshot lúc lập plan — đọc lại khi thực thi.

## Snapshot và phạm vi

- Git (đọc-only): branch `feature/m2d-payment-jobs-routes-ui`, HEAD `2de95d20d9e39ae6bb04a81abdfb1879382c26d1`; `main` = `fd8f93ab2ca1370080b722a8868be34956c310f4`. Working tree có `AGENTS.md`, `docs/ai-tooling.md` (M) và untracked legacy — **bảo toàn**, không stage.
- Q-M5-7: tạo branch `feature/m5a1-outbox-worker` từ `2de95d2` (Git mutation, xin duyệt trong lượt thực thi). Không merge `main`.
- **Lệch so với bảng batch đề xuất trước khi duyệt:** `bin/worker.php outbox` chuyển sang **M5a2** cùng `SymfonyMailer`, `config/mail.php`, compose `worker` + `mailpit`. Lý do: M5a1 chưa có `Mailer` thật nên CLI chưa có consumer (Q10 "không tạo service rỗng"); E02 kiểm được bằng hai connection in-process.
- Q-M5-4(a): email **không** chứa QR, **không** chứa raw ticket token; chỉ thông tin đơn + link. Phần `tickets` của payload được giải mã nhưng bỏ qua.
- Ngoài phạm vi: `/bookings/view`, `/account/bookings/*` (M5b — link trong email trỏ tới route chưa có cho tới M5b), resend/dead UI (M7d), rate limit (M8a).

## Global Constraints

- Mọi mốc thời gian (`now`, `available_at`, `locked_until`, `sent_at`) lấy từ `UTC_TIMESTAMP(6)` của DB, định dạng `Y-m-d H:i:s.u`; host clock không dùng cho lease.
- Lease **120 s**. Backoff sau lần hỏng thứ n (n = `attempts` sau claim): n=1→**60 s**, 2→**300 s**, 3→**900 s**, 4→**3600 s**, 5→**14400 s**; n ≥ **6** ⇒ `dead`. `attempts` tăng **lúc claim** (worker chết giữa chừng cũng tính một lần).
- Không gọi `Mailer::send` khi `pdo()->inTransaction()` là true. Không giữ transaction khi giải mã/dựng email/gửi.
- Fencing: mọi UPDATE sau claim có `WHERE id = ? AND status = 'processing' AND locked_by = ? AND attempts = ?`. 0 dòng ⇒ đã mất quyền sở hữu: không ghi gì thêm, đếm `lost`.
- Owner = `bin2hex(random_bytes(16))` **mới cho mỗi claim** (khuôn `PaymentReconciler`), không hostname/PID.
- At-least-once: email có thể gửi lặp khi worker cũ gửi xong sau khi mất lease; không hứa exactly-once (`database-design.md:311`).
- Worker **chỉ đọc** `bookings`/`booking_items`/`booking_concessions`/`showtimes`; không INSERT/UPDATE bảng nào ngoài `outbox_messages`; không gọi `TokenVault::newToken()`.
- `last_error` chỉ chứa mã lý do cố định (bảng D5), không message exception, email, tên, token, ciphertext. Không `error_log` payload.
- Link guest: `<app_url>/bookings/view#token=<raw view token>` — không bao giờ `?token=`. Link user: `<app_url>/account/bookings/show?code=<bookings.public_code>`. `app_url` từ `config/app.php` (`CINEMA_APP_URL`), bỏ `/` cuối.
- HTML email escape bằng `View::e()`; bản text không escape HTML nhưng mọi dòng chỉ từ dữ liệu DB, không header. Subject cố định, không chứa CR/LF.
- Không migration (`outbox_messages` không có `updated_at` — giữ nguyên schema 004, không thêm cột). Comment tiếng Việt, PSR-12, LF, không đóng `?>` ở file thuần PHP.

## Bản đồ source đã đọc

| Source | Ý nghĩa cho batch |
|---|---|
| `app/Services/Payment/PaymentService.php:581–595` | Confirm ghi outbox `booking_confirmed`, aggregate `booking`/`$bookingId`, dedupe `booking-confirmed:{id}:v1`, payload `{bookingCode, tickets:[{ticketId,rawToken}], accessToken: ?string}`. Không có email/chi tiết ⇒ worker đọc DB. |
| `app/Services/Payment/OutboxWriter.php` | JSON → `TokenVault::encrypt` → `payload_ciphertext` + `key_id`. Worker giải mã ngược lại bằng `decrypt($ciphertext, $keyId)`. |
| `app/Models/OutboxMessage.php` | Chỉ có `insert()` (status `pending`, `available_at = now`). Thêm method claim/fence vào đây. |
| `database/migrations/2026_10_19_004_payments_tickets_operations.up.sql:288–312` | Cột: `status` pending/processing/sent/dead, `attempts` ≥ 0 (không cap), `available_at`, `locked_until`, `locked_by` VARCHAR(64), `provider_message_id` VARCHAR(128), `last_error` TEXT, `sent_at`; index `(status, available_at)`, `(status, locked_until)`; không `updated_at`. |
| `app/Services/Crypto/TokenVault.php:89–110` | `decrypt` ném `TokenVaultException('token decryption failed')` khi kid lạ/ciphertext sai. |
| `app/Models/Booking.php:59` `findById`; `BookingItem::findByBooking` (seatCode/seatType/priceVnd); `BookingConcession::findByBooking` (name/quantity/unitPriceVnd/lineTotalVnd); `Showtime::findAdminById` (movie_title_snapshot, cinema_name, room_code, starts_at, format, language) | Đủ dữ liệu email, **không thêm** method đọc mới. |
| `app/Core/View.php` | `setLayout('')` render không layout; `e()` escape. Template trong `app/Views/emails/`. |
| `config/app.php` | `app_url`, `timezone = 'Asia/Ho_Chi_Minh'`, `app_name`. |
| `tests/Integration/Hold/HoldFixtureTrait.php:330–420` | `deleteOwned()` đã xóa `tickets` và `outbox_messages` (aggregate booking) của fixture; snapshot baseline so sánh khi tearDown. |
| `tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php:1296–1351` | Khuôn dựng booking guest/user → `startAttempt('fake')` → `applyVerified(... CAPTURED ...)`. Fixture M5a1 làm lại cùng khuôn (helper private, không import từ test kia). |

## Quyết định suy ra (không cần duyệt thêm — phản bác khi review nếu sai)

| # | Quyết định | Nguồn |
|---|---|---|
| D1 | Contract: `App\Contracts\Mailer::send(MailMessage $message): MailResult`; lỗi giao gửi ném `App\Contracts\Mail\MailerException` có `reason` ∈ `timeout`/`rejected`/`transport`. Không có `MailResult` dạng ok=false. | roadmap M5 Interfaces; khuôn `App\Contracts\PaymentGateway` + `App\Contracts\Payment\*`. |
| D2 | `FakeMailer` chỉ ở `tests/Support/` (M9a sẽ cần `FailingMailer` dev — làm khi có consumer). | YAGNI; Q10. |
| D3 | Claim = một transaction: `lockNextDue` (`FOR UPDATE SKIP LOCKED`) + `markClaimed`, commit. Due = `(status='pending' AND available_at <= now) OR (status='processing' AND locked_until <= now)`, `ORDER BY available_at, id LIMIT 1`. | `database-design.md:285`. |
| D4 | Heartbeat = `extendLease` một lần **ngay trước** `send` (sau giải mã + đọc DB + render). 0 dòng ⇒ không gửi. Timeout transport của mailer thật (M5a2) phải < lease. | `database-design.md:311` "heartbeat hoặc thời lượng vượt HTTP timeout". |
| D5 | Mọi lỗi theo một đường: attempts < 6 ⇒ `pending` + backoff; ≥ 6 ⇒ `dead`. Mã `last_error`: `decrypt_failed`, `payload_invalid`, `unsupported_event`, `booking_mismatch`, `render_failed`, `mail_timeout`, `mail_rejected`, `mail_transport`. Lỗi DB/infra ⇒ ném ra caller (lease tự hết hạn). | E01; giữ một nhánh lỗi cho đơn giản. |
| D6 | `booking_mismatch` khi: không tìm thấy booking theo `aggregate_id`, `public_code` ≠ `payload.bookingCode`, hoặc `status` ≠ `confirmed`. | Phòng dữ liệu lệch; không gửi email sai đơn. |
| D7 | Chỉ một event `booking_confirmed`; `event_type` khác ⇒ `unsupported_event`. | Chỉ có một producer. |
| D8 | Nội dung: subject `Xác nhận đặt vé - Cinema Booking` (`app_name`); body: tên khách, mã đơn, phim, rạp + phòng, giờ chiếu theo `Asia/Ho_Chi_Minh` dạng `d/m/Y H:i`, danh sách ghế (mã + loại), combo (tên × SL = thành tiền), tổng `total_vnd` dạng `120.000 đ`, một link (D-link theo loại đơn). Loại đơn xác định bằng `payload.accessToken !== null` **và** `bookings.user_id IS NULL`; hai điều kiện lệch nhau ⇒ `booking_mismatch`. | roadmap M5 "link chọn theo loại đơn"; Q-M5-4(a). |

## Review Focus

1. **Worker chết sau khi gửi xong nhưng trước khi mark** — lease hết, worker khác gửi lại và mark `sent`; worker cũ về sau không được ghi đè. Test: `testStaleWorkerCannotOverwriteAfterTakeover` (Task 3).
2. **Mailpit/SMTP treo hoặc 500** — đơn, vé, token không đổi; message lùi theo backoff, không chạy vòng nóng. Test: `testMailerFailureBacksOffWithoutTouchingBooking` (Task 3).
3. **Hàng đợi có message hỏng vĩnh viễn (key sai)** — không chặn message khác phía sau, cuối cùng `dead`, `last_error` không lộ gì. Test: `testUndecryptableMessageDoesNotBlockNextMessage` (Task 3).
4. **Tên khách/tên phim có ký tự HTML** — email hiển thị đúng chữ, không chèn được thẻ. Test: `testHtmlEscapesCustomerAndMovieText` (Task 4).
5. **Email bị chuyển tiếp/lộ link** — link guest chỉ ở fragment, không có ticket token/QR, đơn user không có token nào. Test: `testGuestEmailLinkUsesFragmentNotQuery`, `testAuthenticatedEmailLinksToAccountBooking`, `testEmailContainsNoTicketTokens` (Task 4).

---

## Manifest (C1 = 14 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `app/Contracts/Mailer.php` | A | 2 |
| 2 | `app/Contracts/Mail/MailMessage.php` | A | 2 |
| 3 | `app/Contracts/Mail/MailResult.php` | A | 2 |
| 4 | `app/Contracts/Mail/MailerException.php` | A | 2 |
| 5 | `app/Models/OutboxMessage.php` | M | 1 |
| 6 | `app/Services/Outbox/OutboxWorker.php` | A | 3 |
| 7 | `app/Services/Outbox/BookingConfirmedEmail.php` | A | 4 |
| 8 | `app/Views/emails/booking_confirmed_html.php` | A | 4 |
| 9 | `app/Views/emails/booking_confirmed_text.php` | A | 4 |
| 10 | `tests/Support/FakeMailer.php` | A | 2 |
| 11 | `tests/Integration/Outbox/OutboxFixtureTrait.php` | A | 1 |
| 12 | `tests/Integration/Outbox/OutboxMessageModelTest.php` | A | 1 |
| 13 | `tests/Integration/Outbox/OutboxWorkerTest.php` | A | 3 |
| 14 | `tests/Integration/Outbox/BookingConfirmedEmailTest.php` | A | 4 |
| — | `docs/plans/2026-11-18-m5a1-outbox-worker.md` | A | plan |

Ngoài manifest ⇒ dừng, báo Opus, chờ duyệt. Không sửa `PaymentService`, `OutboxWriter`, migration, compose, `composer.json`, routes.

**Thứ tự Task:** 1 → 2 → 4 → 3 (worker cần builder email). Đánh số giữ theo tầng để Interfaces dễ tra.

---

### Task 1: `OutboxMessage` claim / heartbeat / mark có fencing

**Files:** Modify 5; Create 11, 12.

**Interfaces — Produces** (mọi `$now`/mốc là chuỗi DB `Y-m-d H:i:s.u`):
- `lockNextDue(string $now): ?array{id:int,eventType:string,aggregateType:string,aggregateId:int,payloadCiphertext:string,keyId:string,attempts:int}` — phải gọi trong transaction; SQL theo D3.
- `markClaimed(int $id, string $owner, string $leaseUntil): int` — `status='processing'`, `locked_by`, `locked_until`, `attempts = attempts + 1`.
- `extendLease(int $id, string $owner, int $attempts, string $now, string $leaseUntil): int` — fencing + `locked_until > $now`.
- `markSent(int $id, string $owner, int $attempts, ?string $providerMessageId, string $now): int` — `status='sent'`, `sent_at`, `provider_message_id`, `locked_by/locked_until = NULL`, `last_error = NULL`. Fencing **không** đòi lease còn sống (mail đã đi; chỉ chặn khi đã bị claim lại).
- `markRetry(int $id, string $owner, int $attempts, string $availableAt, string $errorCode): int` — `status='pending'`, `available_at`, `last_error`, lock NULL.
- `markDead(int $id, string $owner, int $attempts, string $errorCode): int` — `status='dead'`, `last_error`, lock NULL.
- `findById(int $id): ?array` (mọi cột, cho test và worker đọc lại).
- `OutboxFixtureTrait`: `secondPdo(): PDO` (cùng config với `$this->pdo`, khuôn helper kết nối thứ hai sẵn có trong test race Payment), `insertTestMessage(string $eventType, int $aggregateId, string $payloadJson, int $availableOffsetSeconds): int` (mã hóa bằng `$this->tokenVault`, `aggregate_type='booking'`, dedupe `m5a1-test:<random>`, `available_at = '2000-01-01 00:00:00' + offset`), `assertNoForeignDueOutbox(): void` (đếm `status IN ('pending','processing') AND available_at < '2000-01-02'` không thuộc test = 0 — chặn test claim nhầm residue), cleanup message test theo dedupe prefix trong tearDown (try/finally).

- [ ] **Step 1 (đỏ):** `OutboxMessageModelTest`
  - `testLockNextDueSkipsRowLockedByOtherConnection` — m1 (offset 0), m2 (offset 1). Conn A `beginTransaction` + `lockNextDue` ⇒ m1. Conn B (`SET SESSION innodb_lock_wait_timeout = 1`) `beginTransaction` + `lockNextDue` ⇒ **m2**, thời gian < 1 s. Rollback cả hai.
  - `testLockNextDueSelectsDueAndExpiredLeaseOnly` — pending tương lai (`available_at = now + 1h`), processing lease còn sống, `sent`, `dead` ⇒ bỏ qua; processing lease hết hạn ⇒ được chọn.
  - `testMarkClaimedIncrementsAttemptsAndSetsLease` — `attempts` 0→1, `locked_by` = owner, `locked_until` = giá trị truyền.
  - `testFencedUpdatesRejectStaleOwnerOrAttempts` — sau claim (owner A, attempts 1) rồi claim lại (owner B, attempts 2): `markSent/markRetry/markDead/extendLease` với (A,1) ⇒ **0** và dòng không đổi; với (B,2) ⇒ 1.
  - `testExtendLeaseFailsWhenLeaseExpired` — (B,2) nhưng `$now >= locked_until` ⇒ 0.
- [ ] **Step 2:** chạy, ghi output đỏ (method chưa tồn tại là SETUP — chỉ tính đỏ khi assertion fail; tạo stub trả 0/null trước để thấy assertion đỏ).
- [ ] **Step 3:** viết method theo Interfaces.
- [ ] **Step 4:** xanh `OutboxMessageModelTest` + regression `tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php` (dùng `OutboxMessage::insert`).

### Task 2: Contract `Mailer` + `FakeMailer`

**Files:** Create 1–4, 10.

**Interfaces — Produces:**
- `interface Mailer { public function send(MailMessage $message): MailResult; }`
- `final class MailMessage` — `__construct(public readonly string $toEmail, public readonly string $toName, public readonly string $subject, public readonly string $html, public readonly string $text)`; ném `InvalidArgumentException` nếu `toEmail` không qua `FILTER_VALIDATE_EMAIL`, `subject`/`toName` chứa `\r` hoặc `\n`, hoặc `html`/`text` rỗng.
- `final class MailResult` — `__construct(public readonly ?string $providerMessageId)`; > 128 ký tự ⇒ `InvalidArgumentException`.
- `final class MailerException extends RuntimeException` — `public readonly string $reason`; `static of(string $reason, ?Throwable $previous = null): self` (reason ngoài `timeout|rejected|transport` ⇒ `InvalidArgumentException`); message = `'mail ' . $reason` (không chứa dữ liệu người nhận).
- `App\Tests\Support\FakeMailer implements Mailer` — `public array $sent` (list `MailMessage`); `failNext(int $times, string $reason): void`; `onSend(?Closure $hook): void` (gọi **trước** khi ghi nhận/ném, nhận `MailMessage`); `send` trả `MailResult('fake-' . n)`.

- [ ] Kiểm qua consumer ở Task 3/4 (không viết test riêng cho value object ngoài một ca): `BookingConfirmedEmailTest::testMailMessageRejectsHeaderInjection` — subject `"a\r\nBcc: x@y"` ⇒ `InvalidArgumentException`.

### Task 4: `BookingConfirmedEmail` + template

**Files:** Create 7, 8, 9, 14.

**Interfaces:**
- Consumes: Task 2 `MailMessage`; Model đọc ở "Bản đồ source".
- Produces: `final class BookingConfirmedEmail` — `__construct(Database $database, string $appUrl, string $appName, string $displayTimezone)`; `build(int $bookingId, array $payload): MailMessage`; lỗi ⇒ ném `\DomainException` với message đúng một mã trong D5 (`payload_invalid`, `booking_mismatch`, `render_failed`); worker map `getMessage()` thành `last_error` sau khi kiểm thuộc allowlist D5 (ngoài allowlist ⇒ `render_failed`).
- Payload hợp lệ: mảng có `bookingCode` (string), `tickets` (array), `accessToken` (string|null); thiếu/sai kiểu ⇒ `payload_invalid`.
- Template nhận biến: `$customerName, $bookingCode, $movieTitle, $cinemaName, $roomCode, $startsAtLocal, $seats (list{seatCode,seatType}), $concessions (list{name,quantity,lineTotalText}), $totalText, $link, $appName`. HTML dùng `$this->e()` cho mọi biến; text in thẳng.

- [ ] **Step 1 (đỏ):** `BookingConfirmedEmailTest` (fixture booking thật đã confirm qua `PaymentService::applyVerified` CAPTURED, như khuôn trong "Bản đồ source"; payload lấy bằng giải mã outbox thật của đơn):
  - `testGuestEmailLinkUsesFragmentNotQuery` — đơn guest: `html` và `text` chứa `$appUrl . '/bookings/view#token=' . $payload['accessToken']`; không chứa `?token=`; `toEmail` = `bookings.customer_email`.
  - `testAuthenticatedEmailLinksToAccountBooking` — đơn user: chứa `'/account/bookings/show?code=' . $publicCode`; không chứa `#token=`.
  - `testEmailContainsNoTicketTokens` — với mọi `rawToken` trong `payload.tickets`: không có trong `html`, `text`, `subject`.
  - `testHtmlEscapesCustomerAndMovieText` — booking `customer_name = '<b>An & Bình</b>'`, `movie_title_snapshot = 'Phim <i>X</i>'` (UPDATE fixture trước build): `html` chứa `&lt;b&gt;An &amp; Bình&lt;/b&gt;`, không chứa `<b>An`; `text` chứa nguyên văn `<b>An & Bình</b>`.
  - `testBodyListsSeatsConcessionsTotalAndLocalTime` — có mã ghế từng `booking_items`, dòng combo (đơn có 1 concession qty 2), tổng định dạng `number_format($total, 0, ',', '.') . ' đ'`, giờ chiếu = `starts_at` UTC đổi sang `Asia/Ho_Chi_Minh` dạng `d/m/Y H:i`.
  - `testRejectsMismatchedBooking` — DataProvider: `bookingCode` khác ⇒ `booking_mismatch`; guest booking + `accessToken = null` ⇒ `booking_mismatch`; payload thiếu `tickets` ⇒ `payload_invalid`; booking id không tồn tại ⇒ `booking_mismatch`.
  - `testMailMessageRejectsHeaderInjection` (Task 2).
- [ ] **Step 2–4:** đỏ → viết → xanh.

### Task 3: `OutboxWorker`

**Files:** Create 6, 13.

**Interfaces:**
- Consumes: Task 1 Model, Task 2 contract, Task 4 builder; `TokenVault::decrypt`.
- Produces: `final class OutboxWorker` — `__construct(Database $database, TokenVault $tokenVault, Mailer $mailer, BookingConfirmedEmail $email)`; `runOnce(int $limit): array{claimed:int,sent:int,retried:int,dead:int,lost:int}` (`$limit` 1..50, ngoài ⇒ `InvalidArgumentException`); hằng `LEASE_SECONDS = 120`, `BACKOFF_SECONDS = [60, 300, 900, 3600, 14400]`, `MAX_ATTEMPTS = 6`. Dừng sớm khi `lockNextDue` trả null.
- Trình tự mỗi message (algorithm cố định):
  1. tx: `now` DB → `lockNextDue` → null thì rollback + dừng; `markClaimed(owner mới, now + 120 s)`; commit.
  2. ngoài tx: `event_type` ≠ `booking_confirmed` ⇒ lỗi `unsupported_event`; `decrypt` lỗi ⇒ `decrypt_failed`; `json_decode` lỗi/không phải mảng ⇒ `payload_invalid`; `BookingConfirmedEmail::build` ⇒ `MailMessage` hoặc mã lỗi.
  3. `extendLease(now mới + 120 s)` = 0 ⇒ `lost++`, sang message kế (không gửi).
  4. `send` (assert không trong transaction). `MailerException` ⇒ mã `mail_<reason>`.
  5. Thành công ⇒ `markSent` (0 ⇒ `lost++`, 1 ⇒ `sent++`). Lỗi ⇒ `attempts >= 6` ? `markDead` (`dead++`) : `markRetry(now + BACKOFF[attempts-1])` (`retried++`); 0 dòng ⇒ `lost++`.

- [ ] **Step 1 (đỏ):** `OutboxWorkerTest` (fixture: booking confirm thật; sau confirm UPDATE `available_at` của outbox đơn đó về `'2000-01-01'` + offset; `runOnce($limit = số message test)`; assert id được claim ⊆ id test):
  - `testSendsBookingConfirmedOnceAndMarksSent` — counters `{claimed:1,sent:1,retried:0,dead:0,lost:0}`; `FakeMailer::$sent` 1 thư tới `customer_email`; dòng `sent`, `sent_at` NOT NULL, `provider_message_id='fake-1'`, `locked_by` NULL, `attempts=1`; `runOnce` lần 2 ⇒ `claimed:0`, vẫn 1 thư.
  - `testWorkerDoesNotIssueTokens` — trước/sau: `COUNT(*)` `tickets`, `booking_access_tokens`, `outbox_messages` của đơn và toàn bộ dòng `bookings` đơn đó giống hệt.
  - `testSendHappensOutsideTransaction` — `onSend` hook assert `$this->pdo->inTransaction() === false`.
  - `testMailerFailureBacksOffWithoutTouchingBooking` (E01) — `failNext(1,'timeout')`: dòng `pending`, `attempts=1`, `last_error='mail_timeout'`, `available_at` ≥ `now_trước_run + 60 s` và ≤ `now_sau_run + 60 s`; booking/tickets/token không đổi.
  - `testBackoffSequenceThenDead` — `failNext(6,'transport')`, lặp 6 lần (mỗi lần UPDATE `available_at` về quá khứ): độ trễ lần 1–5 = `[60,300,900,3600,14400]` s (cùng cách so như trên); lần 6 ⇒ `dead`, `attempts=6`, `last_error='mail_transport'`; lần 7 ⇒ `claimed:0`.
  - `testStaleWorkerCannotOverwriteAfterTakeover` (E02) — worker A (`$this->pdo`) với `onSend` hook: trong hook UPDATE `locked_until` về quá khứ rồi chạy worker B (`secondPdo()`, `FakeMailer` riêng) `runOnce(1)` ⇒ B `{claimed:1,sent:1}`; sau hook A trả về ⇒ counters A `{claimed:1,sent:0,lost:1}`. Dòng cuối: `sent`, `attempts=2`, `provider_message_id` của B. Tổng thư = 2 (at-least-once, ghi trong assert message).
  - `testUndecryptableMessageDoesNotBlockNextMessage` — m1 `key_id='kx'` (lạ), m2 hợp lệ phía sau: `runOnce(2)` ⇒ m1 `pending` `last_error='decrypt_failed'`, m2 `sent`; `last_error` m1 không chứa `customer_email`, raw token hay ciphertext hex.
  - `testUnsupportedEventIsRetriedThenDead` — `event_type='other'`: lần 1 `pending` `unsupported_event`; ép `attempts=5` rồi chạy ⇒ `dead`.
  - `testRunOnceRejectsBadLimit` — 0 và 51 ⇒ `InvalidArgumentException`.
- [ ] **Step 2–4:** đỏ → viết → xanh; regression Task 1, 4.

---

## Verification (mỗi dòng = runtime xin duyệt trong lượt thực thi)

Đọc skill `run-tests` + `verification-before-completion` trước khi chạy. Stack verify bật tay (`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a start`, không `up`/`down`).

| # | Việc | Đạt khi |
|---|---|---|
| G1 | Git: `git switch -c feature/m5a1-outbox-worker` từ `2de95d2` | HEAD = `2de95d2`, status chỉ có M `AGENTS.md`, `docs/ai-tooling.md` + untracked legacy |
| P1 | Preflight đọc-only: `docker compose ls`; identity DB/server UUID theo `run-tests`; `SELECT status, COUNT(*), MIN(available_at) FROM outbox_messages GROUP BY status` trên `cinema_booking_test` | không có `pending`/`processing` `available_at < '2000-01-02'`; ghi số baseline |
| V1 | Mỗi Task: `php -l` file đổi + PHPUnit file test của Task (đỏ rồi xanh), `--display-skipped --display-warnings` | đỏ đúng assertion ghi trong step; xanh `OK`, 0 skip/warning/risky |
| V2 | Regression: `tests/Integration/Payment/`, `tests/Integration/Booking/`, `tests/Integration/Hold/`, `tests/Integration/Security/LogLeakTest.php` | `OK` |
| V3 | Hash host = container 13 file PHP; `git diff --check` trong scope | khớp, exit 0 |
| V4 | Full suite mặc định **2 lần liên tiếp** cùng snapshot | exit 0, cùng số test; số test > 2118 (không dự đoán trước) |
| V5 | Postflight: lại truy vấn P1 + `git status` | outbox không thêm dòng ngoài baseline; status = manifest |
| V6 | `graphify update .` (AST-only) | exit 0 (không phải test) |
| G2 | Sau review PASS + người dùng duyệt: C1 `feat(outbox): add fenced outbox worker and booking confirmation email (M5a1)` (15 path, stage từng path); C2 TASKS 10.1 🟡 (M5a1 xong, còn M5a2) + 10.4 phần OutboxMessage + HANDOFF | blob staged = working tree; `git diff --cached --check` sạch |

Không chạy loop worker, không compose mới, không `composer require`, không migration, không `docker compose down -v`.

## Chưa kiểm / rủi ro còn lại

- Không có mailer thật/SMTP/Mailpit, không CLI, không service `worker` (M5a2). Link email trỏ tới `/bookings/view` và `/account/bookings/show` — **404 cho tới M5b**.
- `lockNextDue` dùng `OR` hai trạng thái + `ORDER BY available_at` — chưa đo với hàng đợi lớn (M8b đo p95).
- Test dựa vào `available_at` năm 2000 để không chạm residue; nếu sau này có service `worker` chạy trên DB test, test có thể tranh message — M5a2 **không** thêm `worker` vào `compose.verify.yaml`.
- Gửi lặp khi mất lease sau khi gửi là chấp nhận (at-least-once); README ghi ở M5a2/M9a.
- Heartbeat chỉ một lần trước `send`; một lần gửi treo quá 120 s (mailer thật không đặt timeout) có thể bị worker khác gửi lại — M5a2 phải đặt timeout transport < 120 s.

## Self-review

- **Spec coverage:** roadmap M5a: `Mailer`/`FakeMailer` (Task 2), claim `FOR UPDATE SKIP LOCKED` lease 120 s + heartbeat + fencing `locked_by`+`attempts` (Task 1, 3), backoff 1/5/15/60/240 phút + 6 lần ⇒ dead (Task 3), email `booking_confirmed` HTML + text, escape, chỉ giải mã, link theo loại đơn (Task 4); E01, E02, `testWorkerDoesNotIssueTokens`, `testGuestEmailLinkUsesFragmentNotQuery`, `testAuthenticatedEmailLinksToAccountBooking` (Task 3, 4); 10.4 phần `OutboxMessage` claim/lease (Task 1). Phần còn lại của M5a (`SymfonyMailer`, `bin/worker.php`, compose `worker`/`mailpit`, notices, Q8 dependency) → M5a2. QR trong email bỏ theo Q-M5-4(a).
- **Type consistency:** `lockNextDue` trả `attempts` **trước** claim; sau `markClaimed` worker dùng `$attempts = $row['attempts'] + 1` cho mọi lệnh fencing, so ngưỡng `MAX_ATTEMPTS` và chọn `BACKOFF_SECONDS[$attempts - 1]`. Mã lỗi D5 dùng chung Task 3/4. `FakeMailer::onSend` dùng ở Task 3 (E02, outside-tx).
- **Lỗ đã sửa khi soát:** bản nháp Task 4 để ngỏ loại exception — chốt `\DomainException` mang mã D5, worker lọc allowlist.
- **Proportion:** không có thân hàm; chỉ trình tự worker (thứ tự claim → heartbeat → send → mark không suy ra từ chữ ký).


## Bàn giao M5a1 — writer Codex

### Branch và phạm vi

- Branch `feature/m5a1-outbox-worker`, HEAD `2de95d20d9e39ae6bb04a81abdfb1879382c26d1`.
- G1: `git switch -c feature/m5a1-outbox-worker` sau khi đối chiếu HEAD đầy đủ, exit 0. Output: `Switched to a new branch 'feature/m5a1-outbox-worker'`.
- Writer triển khai theo thứ tự 1 → 2 → 4 → 3. Kết quả dưới đây được chạy trong lượt này. Review độc lập và G2 còn chờ.

#### git status --short

```text
 M AGENTS.md
 M app/Models/OutboxMessage.php
 M docs/ai-tooling.md
?? .agents/skills/run-tests/
?? .claude/
?? app/Contracts/Mail/
?? app/Contracts/Mailer.php
?? app/Services/Outbox/
?? app/Views/emails/
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5a1-outbox-worker.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
?? tests/Integration/Outbox/
?? tests/Support/FakeMailer.php
```

### File đã đổi, lint và V3

File plan chỉ thêm mục bàn giao ở cuối. `app/Models/OutboxMessage.php` là file tracked, 13 file PHP còn lại là mới. Lệnh `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app php -l <14 file PHP>` exit 0, cả 14 dòng `No syntax errors detected`. Đối chiếu `Get-FileHash -Algorithm SHA256` với `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app sha256sum <14 file PHP>`, exit 0, `SHA256_MATCH=14`.

| Path | SHA256 host | SHA256 container |
|---|---|---|
| `app/Contracts/Mailer.php` | `667dd88aef24eb90fd276f8b37d2935190b08be46a20914426ff796fc9cdea79` | `667dd88aef24eb90fd276f8b37d2935190b08be46a20914426ff796fc9cdea79` |
| `app/Contracts/Mail/MailMessage.php` | `e2968986101ad8d8e1a2f3badb3ca527e7fc3a232d1d23357f01ae1c0ddf24c0` | `e2968986101ad8d8e1a2f3badb3ca527e7fc3a232d1d23357f01ae1c0ddf24c0` |
| `app/Contracts/Mail/MailResult.php` | `f661d5b218ca8d9a6ad881ae860ce1dbce5dd293b5de7a2650cc86722948f861` | `f661d5b218ca8d9a6ad881ae860ce1dbce5dd293b5de7a2650cc86722948f861` |
| `app/Contracts/Mail/MailerException.php` | `fdfb6264e898e7f1808bc436c847168c3edee5d17addb9776893124cbb40fe08` | `fdfb6264e898e7f1808bc436c847168c3edee5d17addb9776893124cbb40fe08` |
| `app/Models/OutboxMessage.php` | `eeb285166ebb5618a0769e82aa914cb278f75c81cf4725966d9d7788f73efbe9` | `eeb285166ebb5618a0769e82aa914cb278f75c81cf4725966d9d7788f73efbe9` |
| `app/Services/Outbox/OutboxWorker.php` | `089689040a6714f3fd211069e7b9396acfd5f50f476a1e7cd2e469b33f431787` | `089689040a6714f3fd211069e7b9396acfd5f50f476a1e7cd2e469b33f431787` |
| `app/Services/Outbox/BookingConfirmedEmail.php` | `b5e5b2ed2f31fba9f3bd699ea125af386d7bc3b9e19b703637eae15528581c07` | `b5e5b2ed2f31fba9f3bd699ea125af386d7bc3b9e19b703637eae15528581c07` |
| `app/Views/emails/booking_confirmed_html.php` | `5f427030143aad2459be0714a20db1bdbb855051f74e51c798eedc7d0498cad6` | `5f427030143aad2459be0714a20db1bdbb855051f74e51c798eedc7d0498cad6` |
| `app/Views/emails/booking_confirmed_text.php` | `8f62dc65f4a998a3fa9bc6d62fd17a85554de19fae8c31361dfda8973904d330` | `8f62dc65f4a998a3fa9bc6d62fd17a85554de19fae8c31361dfda8973904d330` |
| `tests/Support/FakeMailer.php` | `470d4a826dfb5424bb0b32cb6f05eaef9df03d10baea3a6ce346b7382eab4f87` | `470d4a826dfb5424bb0b32cb6f05eaef9df03d10baea3a6ce346b7382eab4f87` |
| `tests/Integration/Outbox/OutboxFixtureTrait.php` | `b0a3bc0985c547349f59825a5952ef8fb2f072900d86bdefe2818f3091c96c43` | `b0a3bc0985c547349f59825a5952ef8fb2f072900d86bdefe2818f3091c96c43` |
| `tests/Integration/Outbox/OutboxMessageModelTest.php` | `6c0d14534ca223d1048f53f2e8f33c6cf6e3b2306cf6406d8137b12ea8f01d5b` | `6c0d14534ca223d1048f53f2e8f33c6cf6e3b2306cf6406d8137b12ea8f01d5b` |
| `tests/Integration/Outbox/OutboxWorkerTest.php` | `0d4f5792e96fec0f945edc3e9caa41e8b7cd92d5f2f9ac3441fd20adecd5cb28` | `0d4f5792e96fec0f945edc3e9caa41e8b7cd92d5f2f9ac3441fd20adecd5cb28` |
| `tests/Integration/Outbox/BookingConfirmedEmailTest.php` | `6fd911ec099eddf2808e7758cc7be34e92adaa00fa963f570d0724707edf5aaf` | `6fd911ec099eddf2808e7758cc7be34e92adaa00fa963f570d0724707edf5aaf` |

`git diff --check -- <14 path manifest và path plan>` exit 0. Kiểm tra trực tiếp cả file PHP untracked: UTF-8 không BOM, LF, có LF cuối file và không có khoảng trắng cuối dòng.

### RED/GREEN và hồi quy gần

Lệnh cơ sở `PHPUNIT` trong các bảng:

```text
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete
```

Từ regression Task 1, thêm `--do-not-cache-result` ngay sau `vendor/bin/phpunit`. Phần lệnh sau đây nối vào lệnh cơ sở, gồm filter nếu có:

| Lượt | Đuôi lệnh | Exit | Dòng tổng kết |
|---|---|---:|---|
| R1a | `tests/Integration/Outbox/OutboxMessageModelTest.php` | 1 | `Tests: 1, Assertions: 15, Failures: 1.` |
| G1a | `tests/Integration/Outbox/OutboxMessageModelTest.php` | 0 | `OK (1 test, 17 assertions)` |
| R1b | `tests/Integration/Outbox/OutboxMessageModelTest.php` | 1 | `Tests: 3, Assertions: 48, Failures: 2.` |
| G1b | `tests/Integration/Outbox/OutboxMessageModelTest.php` | 0 | `OK (3 tests, 52 assertions)` |
| R1c | `tests/Integration/Outbox/OutboxMessageModelTest.php` | 1 | `Tests: 5, Assertions: 86, Failures: 2.` |
| G1c | `tests/Integration/Outbox/OutboxMessageModelTest.php` | 0 | `OK (5 tests, 128 assertions)` |
| Regression Task 1 | `tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php` | 0 | `OK (68 tests, 1720 assertions)` |
| R2 | `--filter 'testMailMessageRejectsHeaderInjection' tests/Integration/Outbox/BookingConfirmedEmailTest.php` | 1 | `Tests: 1, Assertions: 1, Failures: 1.` |
| G2-test | `--filter 'testMailMessageRejectsHeaderInjection' tests/Integration/Outbox/BookingConfirmedEmailTest.php` | 0 | `OK (1 test, 1 assertion)` |
| R4 | `tests/Integration/Outbox/BookingConfirmedEmailTest.php` | 1 | `Tests: 10, Assertions: 183, Failures: 9.` |
| R4-token | `--filter 'testEmailContainsNoTicketTokens' tests/Integration/Outbox/BookingConfirmedEmailTest.php` | 1 | `Tests: 1, Assertions: 21, Failures: 1.` |
| G4 | `tests/Integration/Outbox/BookingConfirmedEmailTest.php` | 0 | `OK (10 tests, 219 assertions)` |
| R3 | `tests/Integration/Outbox/OutboxWorkerTest.php` | 1 | `Tests: 10, Assertions: 194, Failures: 10.` |
| G3 | `tests/Integration/Outbox/OutboxWorkerTest.php` | 0 | `OK (10 tests, 300 assertions)` |
| Regression Task 3 | `tests/Integration/Outbox/OutboxMessageModelTest.php` | 0 | `OK (5 tests, 128 assertions)` |
| Regression Task 3 | `tests/Integration/Outbox/BookingConfirmedEmailTest.php` | 0 | `OK (10 tests, 219 assertions)` |

Tên method trong bảng thuộc file của lượt tương ứng. Hai dòng lỗi link được trích trước mã/token fixture.

| Task | Test | Lượt RED, exit | Assertion RED quan sát được | Lượt GREEN, exit và tổng kết |
|---|---|---|---|---|
| 1 | `testLockNextDueSkipsRowLockedByOtherConnection` | R1a, 1 | `Failed asserting that null is identical to 1498.` | G1a, 0, `OK (1 test, 17 assertions)` |
| 1 | `testLockNextDueSelectsDueAndExpiredLeaseOnly` | R1b, 1 | `Failed asserting that null is identical to 1510.` | G1b, 0, `OK (3 tests, 52 assertions)` |
| 1 | `testMarkClaimedIncrementsAttemptsAndSetsLease` | R1b, 1 | `Failed asserting that 0 is identical to 1.` | G1b, 0, `OK (3 tests, 52 assertions)` |
| 1 | `testFencedUpdatesRejectStaleOwnerOrAttempts` | R1c, 1 | `extendLease` · `Failed asserting that 1 is identical to 0.` | G1c, 0, `OK (5 tests, 128 assertions)` |
| 1 | `testExtendLeaseFailsWhenLeaseExpired` | R1c, 1 | `Failed asserting that 1 is identical to 0.` | G1c, 0, `OK (5 tests, 128 assertions)` |
| 2/4 | `testMailMessageRejectsHeaderInjection` | R2, 1 | `Failed asserting that exception of type "InvalidArgumentException" is thrown.` | G2-test, 0, `OK (1 test, 1 assertion)` |
| 4 | `testGuestEmailLinkUsesFragmentNotQuery` | R4, 1 | `Failed asserting that '<p>Stub</p>' [ASCII](length: 11) contains` (link fragment fixture) | G4, 0, `OK (10 tests, 219 assertions)` |
| 4 | `testAuthenticatedEmailLinksToAccountBooking` | R4, 1 | `Failed asserting that '<p>Stub</p>' [ASCII](length: 11) contains` (link account fixture) | G4, 0, `OK (10 tests, 219 assertions)` |
| 4 | `testEmailContainsNoTicketTokens` | R4-token, 1 | `HTML chứa raw ticket token.` · `Failed asserting that true is false.` | G4, 0, `OK (10 tests, 219 assertions)` |
| 4 | `testHtmlEscapesCustomerAndMovieText` | R4, 1 | `Failed asserting that '<p>Stub</p>' [ASCII](length: 11) contains "&lt;b&gt;An &amp; Bình&lt;/b&gt;" [UTF-8](length: 33).` | G4, 0, `OK (10 tests, 219 assertions)` |
| 4 | `testBodyListsSeatsConcessionsTotalAndLocalTime` | R4, 1 | `Failed asserting that '<p>Stub</p>' [ASCII](length: 11) contains "A1 (Ghế hold test)" [UTF-8](length: 20).` | G4, 0, `OK (10 tests, 219 assertions)` |
| 4 | `testRejectsMismatchedBooking (4 dataset)` | R4, 1 | `Failed asserting that exception of type "DomainException" is thrown.` cho cả 4 dataset | G4, 0, `OK (10 tests, 219 assertions)` |
| 3 | `testSendsBookingConfirmedOnceAndMarksSent` | R3, 1 | `Failed asserting that two arrays are identical.` (`claimed` và `sent` đều 0) | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testWorkerDoesNotIssueTokens` | R3, 1 | `Failed asserting that 0 is identical to 1.` (`sent`) | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testSendHappensOutsideTransaction` | R3, 1 | `Failed asserting that false is true.` (hook chưa được gọi) | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testMailerFailureBacksOffWithoutTouchingBooking` | R3, 1 | `Failed asserting that null is identical to 'mail_timeout'.` | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testBackoffSequenceThenDead` | R3, 1 | `Failed asserting that 0 is identical to 1.` (`retried`) | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testStaleWorkerCannotOverwriteAfterTakeover` | R3, 1 | `Failed asserting that two arrays are identical.` (`claimed` và `lost` đều 0) | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testUndecryptableMessageDoesNotBlockNextMessage` | R3, 1 | `Failed asserting that two arrays are identical.` (`claimed`, `sent`, `retried` đều 0) | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testUnsupportedEventIsRetriedThenDead` | R3, 1 | `Failed asserting that 0 is identical to 1.` (`retried`) | G3, 0, `OK (10 tests, 300 assertions)` |
| 3 | `testRunOnceRejectsBadLimit (0, 51)` | R3, 1 | `Failed asserting that exception of type "InvalidArgumentException" is thrown.` cho cả 2 dataset | G3, 0, `OK (10 tests, 300 assertions)` |

### V2 và V4

Hai lượt V4 dùng lệnh `PHPUNIT` với `--do-not-cache-result`, không có đối số path hay filter. Các lệnh chạy tuần tự.

| Lượt | Đuôi lệnh | Exit | Dòng tổng kết nguyên văn | Skip/warning/deprecation/incomplete/risky |
|---|---|---:|---|---|
| V2 Payment | `tests/Integration/Payment/` | 0 | `OK (201 tests, 3980 assertions)` | 0 |
| V2 Booking | `tests/Integration/Booking/` | 0 | `OK (88 tests, 2568 assertions)` | 0 |
| V2 Hold | `tests/Integration/Hold/` | 0 | `OK (119 tests, 2817 assertions)` | 0 |
| V2 LogLeak | `tests/Integration/Security/LogLeakTest.php` | 0 | `OK (11 tests, 184 assertions)` | 0 |
| V4 lượt 1 | — | 0 | `OK (2143 tests, 32149 assertions)` | 0 |
| V4 lượt 2 | — | 0 | `OK (2143 tests, 32149 assertions)` | 0 |

### P1 và V5

Lệnh `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php` nhận script chỉ đọc qua stdin. UUID kỳ vọng từ hồ sơ `HANDOFF.md` cho đúng project. Sau khi kiểm env và `DATABASE()` / `CURRENT_USER()` / `VERSION()` / `@@server_uuid`, script đọc hai truy vấn:

```sql
SELECT status, COUNT(*) AS row_count, MIN(available_at) AS oldest_available_at
FROM outbox_messages GROUP BY status ORDER BY status;

SELECT COUNT(*) FROM outbox_messages
WHERE status IN ('pending','processing') AND available_at < '2000-01-02';
```

- P1, exit 0. GROUP BY trả 0 dòng. Output nguyên văn:

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
old_pending_or_processing=0
```

- V5, exit 0. GROUP BY trả 0 dòng. Kết quả khớp P1. Output nguyên văn:

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
old_pending_or_processing=0
```

### V6

`graphify update .` exit 0, AST-only. Output: `Updating code graph in . (no LLM needed)...`, `Incremental: re-extracting 14 of 305 scanned files that changed since the last build.` và `Code graph updated.` Graphify báo hai template PHP không sinh symbol và cập nhật nhãn theo hub cho 29 community. V5 và Git status sau V6 trùng nhau. Host SHA256 của cả 14 file PHP vẫn khớp V3 sau V4/V6 (`V4_SNAPSHOT_SHA256_MATCH=14`).

### Lệch plan, phần chưa kiểm và rủi ro

- Trên MySQL 8.4.11, SQL D3 trực tiếp với `OR`, `ORDER BY available_at, id LIMIT 1 FOR UPDATE SKIP LOCKED` cho A dòng đầu nhưng B nhận `null`. Lệnh model test của R1a trên cách triển khai đó exit 1 tại assertion của B, `Failed asserting that null is identical to 1501.` và `Tests: 1, Assertions: 16, Failures: 1.` Bản cuối chọn ứng viên theo điều kiện due và thứ tự D3, sau đó khóa theo PK bằng `FOR UPDATE SKIP LOCKED` và kiểm lại due trên dòng hiện tại. Chữ ký model và ranh giới một transaction mỗi claim giữ theo plan.
- V3 trong bảng plan ghi 13 file. Manifest có 14 file PHP, nên V3 đối chiếu cả 14. P1 dùng exec có pin project và kiểm env/identity. `docker compose ls` và `ps` nằm ngoài allowlist Docker của lượt này.
- Một số ca chung lượt PHPUnit trong cùng Task. R4 ban đầu làm ca ticket-token đỏ ở assertion subject. R4-token chạy lại với stub đưa token fixture vào HTML và đỏ tại assertion chống lộ token. Các lượt Task 1 đầu dùng cache PHPUnit mặc định và đã cập nhật `.phpunit.result.cache` gitignored. Từ regression Task 1 dùng `--do-not-cache-result`.
- Chưa đo thời gian claim trên hàng đợi lớn. Các ca worker gửi qua FakeMailer. SMTP/Mailpit, CLI và worker service thuộc M5a2. Hai route đích của link thuộc M5b. Cơ chế at-least-once cho phép gửi lặp nếu lease hết sau khi gửi nhưng trước khi ghi kết quả.
- Đã dùng `tdd`, `run-tests`, `verification-before-completion` và Graphify. Harness là PHPUnit 10.5.66 trong app verify, PHP 8.4.13. Dừng ở bàn giao writer cho phiên review độc lập.

## Sửa review M5a1 — vòng 1

### Snapshot đầu vòng

Branch `feature/m5a1-outbox-worker`, HEAD `2de95d20d9e39ae6bb04a81abdfb1879382c26d1`. Trước khi sửa, `Get-FileHash -Algorithm SHA256` đối chiếu bảng V3 đạt `V3_SHA256_MATCH=14/14`. P1 xác nhận đúng verify stack và bảng outbox rỗng. Bằng chứng runtime dưới đây được thu trong vòng sửa này.

### Thay đổi theo finding

- **F1 (P2)** — `OutboxWorker::claim()` kiểm tra `commit()` và cả hai lần gọi `rollBack()`. Khi rollback trong catch trả `false`, `PDOException` giữ lỗi gốc trong `previous`. Hai test gọi `runOnce(1)` qua `FaultInjectingPdo`, kiểm tra exception và mailer rỗng. Ca commit kiểm tra thêm dòng fixture vẫn `pending`, `attempts = 0` và `locked_by IS NULL`.
- **F2 (P2)** — Model test giữ assertion lần chọn đầu, claim dòng lease hết hạn với `owner-test` và lease `$now + 1 hour`, rồi assert null ở lần chọn thứ hai với cùng `$now` trong cùng transaction. Đột biến tạm bỏ điều kiện `available_at <= ?` và bind tương ứng của nhánh pending ở cả hai SELECT. Test đỏ tại `OutboxMessageModelTest.php:82` ở lần chọn thứ hai, trả dòng pending tương lai (`id = 1826`). Sau khi khôi phục byte gốc, `F2_RESTORED_SHA256=eeb285166ebb5618a0769e82aa914cb278f75c81cf4725966d9d7788f73efbe9`.
- **F3 (P2)** — Guard `assertNoForeignDueOutbox()` chặn mọi ID ngoài fixture có status `pending` hoặc `processing`, kể cả pending tương lai và processing còn lease. `runOwnedBatch()` giữ `runOnce(count($this->outboxIds))` và hậu kiểm ID claim thuộc fixture. Bộ Outbox xanh với bảng outbox rỗng ngoài fixture. Bỏ qua RED riêng theo phạm vi đã duyệt vì đây là bước siết guard của harness.

### PHPUnit

`PHPUNIT` trong bảng là lệnh sau. Harness dùng PHPUnit 10.5.66 và PHP 8.4.13.

```text
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete
```

| Lượt | Đuôi lệnh `PHPUNIT` | Exit | Dòng kết quả nguyên văn |
|---|---|---:|---|
| F1 RED | `--filter 'testClaim(Commit\|Rollback)ReturningFalsePropagates' tests/Integration/Outbox/OutboxWorkerTest.php` | 1 | `Tests: 2, Assertions: 40, Failures: 2.` |
| F1 GREEN | `--filter 'testClaim(Commit\|Rollback)ReturningFalsePropagates' tests/Integration/Outbox/OutboxWorkerTest.php` | 0 | `OK (2 tests, 42 assertions)` |
| F2 đột biến RED | `--filter testLockNextDueSelectsDueAndExpiredLeaseOnly tests/Integration/Outbox/OutboxMessageModelTest.php` | 1 | `Tests: 1, Assertions: 19, Failures: 1.` |
| F2 sau khôi phục GREEN | `--filter testLockNextDueSelectsDueAndExpiredLeaseOnly tests/Integration/Outbox/OutboxMessageModelTest.php` | 0 | `OK (1 test, 19 assertions)` |
| Outbox regression | `tests/Integration/Outbox/` | 0 | `OK (27 tests, 691 assertions)` |
| Payment regression | `tests/Integration/Payment/` | 0 | `OK (201 tests, 3980 assertions)` |
| Full suite lượt 1 | — | 0 | `OK (2145 tests, 32193 assertions)` |
| Full suite lượt 2 | — | 0 | `OK (2145 tests, 32193 assertions)` |

RED F1, cả hai method `testClaimCommitReturningFalsePropagatesAndSkipsMailer` và `testClaimRollbackReturningFalsePropagates` đều có dòng lỗi sau.

```text
Failed asserting that exception of type "PDOException" is thrown.
```

RED F2 tại `assertNull($this->model->lockNextDue($now))`. Các dòng đầu và cuối của assertion nguyên văn:

```text
Failed asserting that Array &0 [
    'id' => 1826,
```

```text
] is null.

/var/www/html/tests/Integration/Outbox/OutboxMessageModelTest.php:82
```

Hai full suite chạy tuần tự, dùng cấu hình mặc định và không truyền path/filter. Các lượt GREEN và hồi quy không có skip, warning, deprecation, incomplete hoặc risky do PHPUnit báo.

### P1 và V5

Cả hai lượt dùng `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php` và nhận cùng script chỉ đọc qua stdin. Script kiểm env, `DATABASE()`, `CURRENT_USER()`, `VERSION()` và `@@server_uuid`, rồi đọc GROUP BY status và đếm pending/processing cũ theo truy vấn ở bàn giao trước. Script yêu cầu GROUP BY trả 0 dòng.

| Lượt | Exit | Kết quả |
|---|---:|---|
| P1 trước test | 0 | `status_groups=0`, `old_pending_or_processing=0` |
| V5 sau full suite lượt 2 | 0 | `status_groups=0`, `old_pending_or_processing=0` |

Output nguyên văn giống nhau ở P1 và V5.

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
old_pending_or_processing=0
status_groups=0
```

### Lint và SHA256 host = container

`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php -l <14 path>` exit 0, cả 14 dòng `No syntax errors detected`. `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app sha256sum <14 path>` exit 0. Đối chiếu với `Get-FileHash -Algorithm SHA256` đạt `SHA256_MATCH=14/14`. Hash host của cả 14 file được đối chiếu lại sau V5 và vẫn khớp. Bốn file sửa đều là PHP untracked, đã kiểm trực tiếp UTF-8 không BOM, LF, LF cuối file và không có khoảng trắng cuối dòng.

| Path | SHA256 host = container | Đổi so với V3 |
|---|---|---|
| `app/Contracts/Mailer.php` | `667dd88aef24eb90fd276f8b37d2935190b08be46a20914426ff796fc9cdea79` | Không |
| `app/Contracts/Mail/MailMessage.php` | `e2968986101ad8d8e1a2f3badb3ca527e7fc3a232d1d23357f01ae1c0ddf24c0` | Không |
| `app/Contracts/Mail/MailResult.php` | `f661d5b218ca8d9a6ad881ae860ce1dbce5dd293b5de7a2650cc86722948f861` | Không |
| `app/Contracts/Mail/MailerException.php` | `fdfb6264e898e7f1808bc436c847168c3edee5d17addb9776893124cbb40fe08` | Không |
| `app/Models/OutboxMessage.php` | `eeb285166ebb5618a0769e82aa914cb278f75c81cf4725966d9d7788f73efbe9` | Không |
| `app/Services/Outbox/OutboxWorker.php` | `a4ab6577f6c84fcea83546cbb24e2d9b57093f5d0d547added913b4c64866675` | Có |
| `app/Services/Outbox/BookingConfirmedEmail.php` | `b5e5b2ed2f31fba9f3bd699ea125af386d7bc3b9e19b703637eae15528581c07` | Không |
| `app/Views/emails/booking_confirmed_html.php` | `5f427030143aad2459be0714a20db1bdbb855051f74e51c798eedc7d0498cad6` | Không |
| `app/Views/emails/booking_confirmed_text.php` | `8f62dc65f4a998a3fa9bc6d62fd17a85554de19fae8c31361dfda8973904d330` | Không |
| `tests/Support/FakeMailer.php` | `470d4a826dfb5424bb0b32cb6f05eaef9df03d10baea3a6ce346b7382eab4f87` | Không |
| `tests/Integration/Outbox/OutboxFixtureTrait.php` | `7296fa8d71fef1774c85d12ecab1e5477069eb001826289cfe23596971729efd` | Có |
| `tests/Integration/Outbox/OutboxMessageModelTest.php` | `66d6369cf33aa84a21b1d178227b6ade2b734c4ef01fb1ebf111861d7162853b` | Có |
| `tests/Integration/Outbox/OutboxWorkerTest.php` | `0671102fa8a13a597804987bd9cc9db0b964f366ad3f74c3d0dff62c0e172a42` | Có |
| `tests/Integration/Outbox/BookingConfirmedEmailTest.php` | `6fd911ec099eddf2808e7758cc7be34e92adaa00fa963f570d0724707edf5aaf` | Không |

### Git và Graphify

- `git diff --check` exit 0. `git diff --check -- <4 file sửa, model và plan>` cũng exit 0. Git có cảnh báo chuẩn hóa CRLF cho `AGENTS.md` đang có thay đổi từ trước.
- `graphify update .` exit 0 khi chạy ngoài sandbox để gọi được Python đã cài. Output `Updating code graph in . (no LLM needed)...`, `Incremental: re-extracting 4 of 305 scanned files that changed since the last build.` và `Code graph updated.` Lần đầu trong sandbox exit 1 không có output. `python -m graphify update .` qua Python mặc định trong sandbox exit 1 với `No module named graphify`.
- `git status --short` exit 0, danh sách path trùng đầu vòng. Git cảnh báo không đọc được global ignore trong sandbox.

```text
 M AGENTS.md
 M app/Models/OutboxMessage.php
 M docs/ai-tooling.md
?? .agents/skills/run-tests/
?? .claude/
?? app/Contracts/Mail/
?? app/Contracts/Mailer.php
?? app/Services/Outbox/
?? app/Views/emails/
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5a1-outbox-worker.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
?? tests/Integration/Outbox/
?? tests/Support/FakeMailer.php
```

### Phần chưa kiểm

Hai fault case F1 chạy riêng cho commit và rollback của nhánh không có dòng due. Nhánh rollback trả false trong catch được kiểm bằng source, chưa có ca fault riêng. F3 được xác minh trên DB sạch ngoài fixture; chưa chèn dòng ngoại lai để thử nhánh từ chối. Ca gửi thư dùng FakeMailer. SMTP/Mailpit và worker CLI thuộc M5a2. Đã dùng `receiving-code-review`, `tdd`, `run-tests`, `verification-before-completion` và `graphify`. Dừng tại bàn giao writer, chờ review độc lập.
