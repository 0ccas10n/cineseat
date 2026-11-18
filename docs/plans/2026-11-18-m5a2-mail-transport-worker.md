# M5a2 — SMTP mailer + `bin/worker.php outbox` + Mailpit (TASKS 10.1 phần 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> Dòng trên là khuôn của skill `writing-plans`, không xác nhận runtime có skill `superpowers:*`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò (Q-M5-9):** Opus điều phối, soát, chạy G4 và stage/commit khi được duyệt; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Một writer working tree tại một thời điểm. Quyền Docker/DB/PHPUnit/Git/Composer chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). TDD theo skill `tdd`.
>
> **Trạng thái:** r1 18/11/2026 — chờ người dùng duyệt plan + manifest. Lượt lập plan chỉ đọc source và ghi duy nhất file này.

**Goal:** Message outbox `booking_confirmed` (M5a1) được một tiến trình nền thật gửi qua SMTP: dev gửi vào Mailpit, verify stack có Mailpit riêng để test tích hợp, production thiếu cấu hình mail thì worker dừng ngay thay vì bỏ thư.

**Architecture:** `App\Services\Mail\SymfonyMailer` cài `App\Contracts\Mailer` (M5a1) bằng transport SMTP của `symfony/mailer` 7.4, timeout socket đặt tường minh, đổi exception Symfony sang `MailerException` (`timeout`/`rejected`/`transport`). `bin/worker.php outbox` dựng `Database` + `TokenVault` + `SymfonyMailer` + `BookingConfirmedEmail` rồi lặp `OutboxWorker::runOnce()`; khuôn CLI theo `bin/reconcile-payments.php` (tham số chặt, chỉ in bộ đếm) và heartbeat/`--health` theo `bin/scheduler.php`. Compose dev thêm `worker` + `mailpit` (profile `dev`); verify thêm `mailpit` (profile `mail`), **không** thêm `worker`.

**Tech Stack:** PHP 8.4.13, `symfony/mailer` ^7.4 (MIT, kèm dependency bắc cầu), Mailpit (`axllent/mailpit`, MIT), PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a`, `ext-curl` cho test đọc API Mailpit.

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục M5 (dòng 300–316); `docs/requirements.md` mục 7 Q8, Q10; plan M5a1 D4 + "Rủi ro" (dòng 208–212); `TASKS.md` 10.1. Quyết định **Q-M5a2-1…Q-M5a2-11 đã duyệt 18/11/2026** (bảng dưới). Đường dẫn/dòng là snapshot lúc lập plan — đọc lại khi thực thi.

## Snapshot và phạm vi

- Git (đọc-only): branch `feature/m5a1-outbox-worker`, HEAD `d376264` (C2 M5a1); C1 M5a1 `446b9c6`. Working tree có `AGENTS.md`, `docs/ai-tooling.md` (M) và untracked legacy (`.agents/skills/run-tests/`, `.claude/`, 5 plan cũ, 3 `scripts/*`) — **bảo toàn**, không stage.
- Branch thực thi: `feature/m5a2-mail-transport-worker` tách từ `d376264` (Opus tạo khi được duyệt, Git mutation).
- Hiện trạng: `composer.json` chỉ có `phpunit`; `composer.lock` + `vendor/` đang gitignore; `vendor/` là bind mount dùng chung giữa stack dev và verify. Dockerfile chỉ thêm `pdo_mysql`, `zip`; không `pcntl`. `compose.yaml` có `app`, `db`, `scheduler`; `compose.verify.yaml` có `app`, `db`, `scheduler` (profile `scheduler`).
- Ngoài phạm vi: `/bookings/view`, `/account/bookings/*` (M5b — link trong thư vẫn 404), QR (M5b), resend/dead UI (M7d), README at-least-once (M9a), mọi thay đổi `OutboxWorker`/`OutboxMessage`/`BookingConfirmedEmail` hoặc template M5a1.

## Quyết định đã duyệt (18/11/2026)

| # | Quyết định |
|---|---|
| Q-M5a2-1 | `symfony/mailer` nhánh **7.4 LTS**, ràng buộc `^7.4`. Bản và license thật kiểm bằng `composer show` / `composer licenses` lúc chạy, ghi output vào bàn giao. |
| Q-M5a2-2 | **Commit `composer.lock`**: bỏ dòng `composer.lock` khỏi `.gitignore`. |
| Q-M5a2-3 | `composer require` chạy **một lần** trong `app` của verify stack (cần mạng); Dockerfile không đổi, không build lại image. |
| Q-M5a2-4 | `config/mail.php` đọc `CINEMA_MAIL_DSN`, `CINEMA_MAIL_FROM`. Dev/test thiếu DSN ⇒ `smtp://mailpit:1025`; **production thiếu DSN ⇒ worker thoát lỗi cấu hình**. Không DSN `null://`. Không in DSN ra log. `.env.example` có dòng mẫu. |
| Q-M5a2-5 | Timeout socket SMTP **30 s** đặt trong adapter (tham số constructor; test truyền 1 s). Không dựa `default_socket_timeout`. |
| Q-M5a2-6 | SMTP 5xx ⇒ `rejected`; quá timeout kết nối/đọc ⇒ `timeout` (không dò chuỗi message); còn lại ⇒ `transport`. |
| Q-M5a2-7 | `bin/worker.php outbox` vòng lặp dài: `runOnce(limit)`, rỗng ⇒ ngủ 5 s; `--once`; heartbeat + `--health` như scheduler; chỉ in bộ đếm khi `claimed > 0`; không `pcntl`. |
| Q-M5a2-8 | `compose.yaml`: `worker` **và** `mailpit` cùng profile `dev`; Mailpit ghim tag; UI `127.0.0.1:8025`, SMTP 1025 chỉ nội bộ. |
| Q-M5a2-9 | `compose.verify.yaml`: `mailpit` profile `mail`, **không** `worker`. Test SMTP thật + đọc lại qua API Mailpit bằng `ext-curl`; ca timeout dùng socket nghe trong process test. Cần một lần `up -d mailpit` trên verify (duyệt riêng). |
| Q-M5a2-10 | G4 nhẹ trên stack dev: bật profile `dev`, 1 đơn qua fake payment ⇒ Mailpit nhận **đúng 1** thư; link 404 là đúng hẹn. |
| Q-M5a2-11 | `THIRD-PARTY-NOTICES.md` thêm mục "Composer dependencies (runtime)" (gói, bản, license từ `composer licenses`) + image Mailpit; chỉ trỏ nguồn, không chép văn bản license. |

## Global Constraints

- Không sửa file M5a1 (`OutboxWorker`, `OutboxMessage`, contract `Mail*`, `BookingConfirmedEmail`, template) — ngoại lệ duy nhất là `OutboxFixtureTrait` (manifest #15). Cần sửa thêm ⇒ dừng, báo Opus.
- `SymfonyMailer` chỉ nhận scheme `smtp` hoặc `smtps`; scheme khác (gồm `null`, `sendmail`, `native`) ⇒ `InvalidArgumentException` lúc dựng. Timeout phải 1…60 s (luôn < lease 120 s).
- Không ghi DSN, mật khẩu SMTP, email người nhận, subject, nội dung, token, ciphertext ra stdout/stderr/log. Lỗi CLI chỉ in `get_class($e)` (khuôn `bin/reconcile-payments.php`).
- `MailResult::$providerMessageId` lấy từ `SentMessage::getMessageId()`; dài hơn 128 ký tự ⇒ `null` (không cắt chuỗi, không ném).
- Worker không bắt lỗi DB để lặp tiếp: `runOnce()` ném ⇒ in tên lớp lỗi, exit 1; compose `restart: unless-stopped` dựng lại tiến trình với connection mới.
- Test cần Mailpit **fail, không skip** khi Mailpit verify không tới được (thông báo rõ phải `--profile mail`). Test chỉ đọc/xóa thư theo **người nhận ngẫu nhiên của chính test**, không xóa toàn hộp thư.
- Lệnh `docker compose config` **không** được in cấu hình đã nội suy (có mật khẩu từ `.env`): chỉ dùng `config --quiet` và `config --services`.
- PSR-12, LF, comment tiếng Việt, không `?>` ở file thuần PHP. Không migration.

## Bản đồ source đã đọc

| Source | Ý nghĩa cho batch |
|---|---|
| `app/Contracts/Mailer.php`, `app/Contracts/Mail/*` | `send(MailMessage): MailResult`; `MailMessage` (toEmail, toName, subject, html, text — đã chặn CR/LF và email sai); `MailerException::of('timeout'|'rejected'|'transport', ?Throwable)`. |
| `app/Services/Outbox/OutboxWorker.php` | Constructor `(Database, TokenVault, Mailer, BookingConfirmedEmail)`; `runOnce(int $limit 1..50): array{claimed,sent,retried,dead,lost}`; `MailerException` ⇒ `mail_<reason>`. |
| `app/Services/Outbox/BookingConfirmedEmail.php` | Constructor nhận `Database` + cấu hình app (đọc lại khi thực thi để dựng đúng trong CLI, theo `makeWorker()` ở `OutboxWorkerTest.php:297`). |
| `bin/reconcile-payments.php` | Khuôn CLI: regex tham số, exit 2 khi sai, `config/app.php` + `config/database.php`, `TokenVault::fromKeySpec($config['app_keys'])`, stdout một dòng `k=v`, stderr chỉ tên lớp. |
| `bin/scheduler.php` | Heartbeat ghi nguyên tử (`.tmp` + rename) JSON `at`/`pid`; `--health [--max-age=N]` so `filemtime`; env đường dẫn heartbeat; không `pcntl`. |
| `tests/Integration/Hold/SchedulerCliTest.php`, `tests/Unit/Bin/SchedulerLoopTest.php` | Khuôn test CLI bằng `proc_open([PHP_BINARY, ...])`, env truyền tường minh. |
| `tests/Integration/Outbox/OutboxFixtureTrait.php` | `confirmedBooking()` tạo đơn confirmed + outbox thật; `tokenVault` dựng từ khóa ngẫu nhiên inline; `assertNoForeignDueOutbox()` chặn mọi pending/processing ngoài fixture. |
| `compose.yaml`, `compose.verify.yaml` | Khuôn service `scheduler` (cùng image, `working_dir`, env DB/keys, healthcheck CLI). Verify: không publish cổng, không `container_name`, network riêng. |
| `config/app.php` | `app_env`, `app_url`, `app_keys`. Chưa có khóa `mail`. |

## Quyết định suy ra (không cần duyệt thêm — phản bác khi review nếu sai)

| # | Quyết định | Lý do |
|---|---|---|
| D1 | `config/mail.php` trả `['dsn' => ?string, 'from_email' => string, 'from_name' => string, 'timeout_seconds' => 30]`; **không** gắn vào `config/app.php` (chỉ worker dùng). Biến env rỗng coi như thiếu. `CINEMA_MAIL_FROM` dạng địa chỉ trần; tên gửi lấy `app_name`. | Không đẩy config mail vào mọi request web. |
| D2 | `SymfonyMailer::fromConfig(array $mail, string $appEnv): self` kiểm: production + DSN thiếu ⇒ `InvalidArgumentException`; dev/test thiếu ⇒ `smtp://mailpit:1025`; scheme ngoài `smtp`/`smtps` ⇒ lỗi; `from_email` sai ⇒ lỗi; timeout ngoài 1…60 ⇒ lỗi. Constructor `(TransportInterface $transport, Address $from)` chỉ dùng nội bộ/test. Message lỗi không chứa DSN. | Validation tại trust boundary, một chỗ. |
| D3 | Timeout: dựng transport bằng `Transport::fromDsn()`, kiểm `instanceof EsmtpTransport`, gọi `getStream()->setTimeout($seconds)`. Writer xác nhận API này trong `vendor/symfony/mailer` bản đã cài trước khi code; không có ⇒ dừng, báo Opus. | Q-M5a2-5. |
| D4 | Phân loại lỗi (Q-M5a2-6): `TransportExceptionInterface` có `getCode()` 500…599 ⇒ `rejected`. Timeout ⇒ `timeout` chỉ khi xác định được bằng trạng thái stream (`stream_get_meta_data()['timed_out']` qua stream của transport) hoặc lớp/mã lỗi của Symfony; **nếu bản đã cài không lộ được tín hiệu đó mà không dò chuỗi message ⇒ đổi sang `transport`, ghi rõ trong bàn giao** (hành vi worker không đổi vì cả ba mã đều retry). Mọi `Throwable` khác của Symfony trong `send` ⇒ `transport`. Exception gốc luôn nằm ở `previous`. | Q-M5a2-6; không dò chuỗi. |
| D5 | Ca `rejected` dùng Mailpit verify với `MP_SMTP_ALLOWED_RECIPIENTS` (regex) để từ chối người nhận ngoài mẫu. Writer xác nhận biến này có trong **bản Mailpit đã ghim** (tài liệu/`--help` của image) trước khi dùng; không có ⇒ dừng, báo Opus (phương án dự phòng: script SMTP giả trong `tests/Support/`, cần duyệt manifest). | Không tự viết SMTP server khi Mailpit làm được. |
| D6 | `bin/worker.php outbox [--once] [--limit=1..50] [--heartbeat=<path>]` và `bin/worker.php outbox --health [--max-age=N] [--heartbeat=<path>]`. Mặc định `--limit=20`, ngủ 5 s khi `claimed = 0`, heartbeat env `CINEMA_WORKER_HEARTBEAT` rồi `/tmp/cinema-worker.heartbeat`, ghi sau **mỗi** vòng (kể cả rỗng). Sai tham số/thiếu subcommand ⇒ exit 2. Lỗi cấu hình (DSN production thiếu, `app_keys` rỗng/sai) ⇒ exit 2, stderr `[worker] cấu hình mail/keys không hợp lệ` (không nội dung). `--once` exit 0 nếu không ném. | Khuôn scheduler/reconcile. |
| D7 | Stdout chỉ khi `claimed > 0`: `[worker] claimed=N sent=N retried=N dead=N lost=N`. Lỗi `runOnce` ⇒ stderr `[worker] lỗi outbox: <Class>`, exit 1. | F1c log hygiene. |
| D8 | Heartbeat: copy logic ghi nguyên tử + `--health` của scheduler vào `bin/worker.php` (hai script độc lập, ~30 dòng). **Không** tách ra `bin/lib/` trong batch này. | shortcut: trùng ~30 dòng với scheduler, gom vào `bin/lib/` khi có CLI thứ ba cần heartbeat. |
| D9 | Mailpit ghim **tag + digest** (khuôn Composer trong Dockerfile); writer lấy tag stable mới nhất đã phát hành ≥ 2 tuần, ghi nguồn xác minh. Dev: publish `127.0.0.1:8025:8025` (UI), không publish 1025. Verify: không publish cổng nào; test gọi `http://mailpit:8025` và `smtp://mailpit:1025` trong network verify. | Q-M5a2-8/9; quy tắc cô lập verify. |
| D10 | Service `worker` (dev): cùng image `cinema_booking_app:dev`, `command: ["php", "bin/worker.php", "outbox"]`, `working_dir`, `restart: unless-stopped`, `depends_on` db healthy + mailpit started, env như `scheduler` + `CINEMA_APP_URL`, `CINEMA_MAIL_DSN`/`CINEMA_MAIL_FROM` (mặc định rỗng ⇒ D1), healthcheck `--health --max-age=60`. | Q10. |
| D11 | Test đọc Mailpit qua helper `tests/Support/MailpitClient.php` (`curl`): `search(string $recipient): list<array>` và `deleteByRecipient(string $recipient): void`, base URL từ env `CINEMA_TEST_MAILPIT_URL` (mặc định `http://mailpit:8025`). Hai file test dùng chung ⇒ đáng tách helper. | Tránh lặp curl. |
| D12 | `OutboxFixtureTrait` giữ chuỗi khóa trong property `tokenKeySpec` để test CLI truyền `CINEMA_APP_KEYS` cho subprocess; không đổi hành vi khác. | CLI cần cùng khóa với fixture. |

## Review Focus

1. **Production quên cấu hình mail** — worker phải dừng (exit 2) chứ không chạy với transport bỏ thư. Test: `testProductionWithoutDsnIsRejected` (Task 2), `testWorkerExitsOnMissingProductionDsn` (Task 3).
2. **SMTP treo** — `send` trả `MailerException('timeout')` trong ~timeout, không treo tới lease. Test: `testSilentServerTimesOut` (Task 2).
3. **Lộ dữ liệu qua log** — stdout/stderr của worker không chứa email khách, token, DSN. Test: `testWorkerOutputHasNoSecretsOrRecipients` (Task 3).
4. **Worker chạy trên DB test** — verify stack không có service `worker`; test CLI chỉ chạy `--once --limit=<số message fixture>` sau guard. Kiểm: `compose.verify.yaml` diff + `testWorkerOnceSendsFixtureMessageToMailpit` (Task 3).
5. **Dependency** — chỉ `symfony/mailer` và các gói nó kéo theo; mọi license là MIT/BSD-compatible và có trong notices. Kiểm: output `composer licenses` (Task 1, Task 4).

---

## Manifest (C1 = 15 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `composer.json` | M | 1 |
| 2 | `composer.lock` | A | 1 |
| 3 | `.gitignore` | M | 1 |
| 4 | `config/mail.php` | A | 2 |
| 5 | `app/Services/Mail/SymfonyMailer.php` | A | 2 |
| 6 | `compose.verify.yaml` | M | 2 |
| 7 | `tests/Support/MailpitClient.php` | A | 2 |
| 8 | `tests/Unit/Mail/SymfonyMailerConfigTest.php` | A | 2 |
| 9 | `tests/Integration/Mail/SymfonyMailerTest.php` | A | 2 |
| 10 | `bin/worker.php` | A | 3 |
| 11 | `tests/Integration/Outbox/WorkerCliTest.php` | A | 3 |
| 12 | `compose.yaml` | M | 4 |
| 13 | `.env.example` | M | 4 |
| 14 | `THIRD-PARTY-NOTICES.md` | M | 4 |
| 15 | `tests/Integration/Outbox/OutboxFixtureTrait.php` | M | 3 |
| — | `docs/plans/2026-11-18-m5a2-mail-transport-worker.md` | A | plan |

`vendor/` thay đổi do Task 1 nhưng gitignore, không thuộc commit. Ngoài manifest ⇒ dừng, báo Opus, chờ duyệt.

**Thứ tự:** Task 1 → 2 → 3 → 4. Hai lệnh runtime cần duyệt **riêng** trong lượt writer: **R1** `composer require` (Task 1), **R2** `--profile mail up -d mailpit` trên verify (Task 2 Step 3).

---

### Task 1: Dependency `symfony/mailer` + `composer.lock`

**Files:** Modify 1, 3; Create 2.

- [ ] **Step 1:** P0 — ghi `composer show --direct` và `php -m | grep -E 'curl|iconv|mbstring|ctype'` trong `app` verify (read-only) vào bàn giao.
- [ ] **Step 2 (R1):** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app composer require "symfony/mailer:^7.4" --no-interaction`. Ghi nguyên văn dòng `Locking`/`Installing` và exit.
- [ ] **Step 3:** Bỏ dòng `composer.lock` khỏi `.gitignore` (giữ `vendor/`, giữ comment khối). `git check-ignore composer.lock` ⇒ exit 1.
- [ ] **Step 4:** `composer validate --no-check-publish`, `composer licenses --no-dev --format=json` (lưu tóm tắt gói/bản/license vào bàn giao), `composer show symfony/mailer`. Mọi license phải là MIT hoặc BSD; khác ⇒ dừng, báo Opus.
- [ ] **Step 5:** Full suite một lần (dependency mới không được phá test cũ): `OK (...)` nguyên văn.

### Task 2: `config/mail.php` + `SymfonyMailer` + Mailpit verify

**Files:** Create 4, 5, 7, 8, 9; Modify 6.

**Interfaces — Produces:**
- `config/mail.php` theo D1.
- `App\Services\Mail\SymfonyMailer implements Mailer`: `public static function fromConfig(array $mail, string $appEnv, string $fromName): self` (D2, D3); `public function send(MailMessage $message): MailResult` — dựng `Symfony\Component\Mime\Email` (from, to `Address($toEmail, $toName)`, subject, html, text), gửi qua transport, trả `MailResult(messageId|null)` theo Global Constraints; lỗi theo D4.
- `tests/Support/MailpitClient` theo D11.

- [ ] **Step 1 (đỏ → xanh, unit, không mạng):** `SymfonyMailerConfigTest`
  - `testProductionWithoutDsnIsRejected` — `fromConfig(['dsn' => null, ...], 'production', ...)` ⇒ `InvalidArgumentException`, message không chứa `smtp`.
  - `testDevWithoutDsnDefaultsToMailpit` — không ném; (kiểm qua transport `__toString()` chứa `mailpit:1025`).
  - `testRejectsNonSmtpSchemes` — data provider `null://null`, `sendmail://default`, `native://default` ⇒ lỗi.
  - `testRejectsInvalidFromAndTimeout` — from sai; timeout 0 và 61 ⇒ lỗi.
  - `testDsnNeverAppearsInErrorMessage` — DSN có `user:secret@` sai scheme ⇒ message không chứa `secret`.
- [ ] **Step 2 (đỏ → xanh, in-process socket):** `SymfonyMailerTest` (group integration)
  - `testSilentServerTimesOut` — `stream_socket_server('tcp://127.0.0.1:0')` không `accept`; `fromConfig` với DSN tới cổng đó, timeout 1 ⇒ `MailerException` reason `timeout` (hoặc `transport` nếu D4 rơi vào nhánh dự phòng — assert theo nhánh đã chọn và ghi lý do), thời gian < 3 s.
  - `testRefusedConnectionIsTransport` — mở rồi đóng server để lấy cổng trống ⇒ `transport`, `previous` khác null.
- [ ] **Step 3 (R2):** thêm `mailpit` vào `compose.verify.yaml` (profile `mail`, D9, không cổng, network verify, `MP_SMTP_ALLOWED_RECIPIENTS` theo D5, comment tiếng Việt theo khối quy tắc cô lập ở đầu file). Chạy `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail up -d mailpit` (chỉ service này), rồi `... ps mailpit` và `... exec -T app php -r` gọi `http://mailpit:8025/api/v1/info` (in HTTP status + version, không in gì khác).
- [ ] **Step 4 (đỏ → xanh, Mailpit thật):** `SymfonyMailerTest`
  - `testSendsHtmlAndTextToMailpit` — người nhận `m5a2-<random>@example.com`, tên có dấu tiếng Việt; Mailpit có đúng 1 thư cho người nhận đó; subject, from, to, phần HTML và text khớp; `providerMessageId` khác null và khớp `MessageID` Mailpit báo (so sánh sau khi bỏ `<>` nếu có). Cleanup `deleteByRecipient` trong `finally`.
  - `testRecipientRejectedIsRejected` — người nhận ngoài mẫu D5 ⇒ reason `rejected`, Mailpit không có thư.
  - `testMailpitUnreachableFailsLoudly` — không phải test riêng: `MailpitClient` ném `RuntimeException('Mailpit verify không tới được; chạy --profile mail')` khi curl lỗi (assert gián tiếp qua code review, không tắt Mailpit trong test).

### Task 3: `bin/worker.php outbox`

**Files:** Create 10, 11; Modify 15.

**Interfaces — Produces:** CLI theo D6, D7, D8. **Consumes:** `OutboxWorker`, `SymfonyMailer::fromConfig`, `BookingConfirmedEmail`, `TokenVault::fromKeySpec`, `Database`.

- [ ] **Step 1:** `OutboxFixtureTrait` thêm `tokenKeySpec` (D12). Chạy lại `tests/Integration/Outbox/` ⇒ xanh, số test không đổi.
- [ ] **Step 2 (đỏ → xanh):** `WorkerCliTest` (group integration; khuôn `SchedulerCliTest`: `proc_open([PHP_BINARY, 'bin/worker.php', ...])`, env tường minh gồm DB verify, `CINEMA_APP_KEYS = tokenKeySpec`, `CINEMA_MAIL_DSN`, `CINEMA_APP_ENV`, heartbeat trong thư mục tạm của test)
  - `testInvalidArgumentsExitTwo` — thiếu subcommand, subcommand lạ, `--limit=0`, `--limit=51`, `--once --health` ⇒ exit 2.
  - `testWorkerExitsOnMissingProductionDsn` — `CINEMA_APP_ENV=production`, DSN rỗng ⇒ exit 2, stderr không chứa `smtp`.
  - `testWorkerOnceSendsFixtureMessageToMailpit` — `confirmedBooking()` (guest), guard, `--once --limit=1` với DSN Mailpit verify ⇒ exit 0; stdout đúng `[worker] claimed=1 sent=1 retried=0 dead=0 lost=0`; outbox `sent`; Mailpit có đúng 1 thư cho email khách. Cleanup Mailpit theo người nhận.
  - `testWorkerOnceRetriesWhenSmtpRefuses` — DSN tới cổng đóng ⇒ exit 0, `retried=1`, `last_error = 'mail_transport'`, booking không đổi.
  - `testWorkerOutputHasNoSecretsOrRecipients` — gộp stdout+stderr của hai ca trên: không chứa email khách, `bookingCode`, raw access token, raw ticket token (lấy từ payload fixture), DSN, `tokenKeySpec`.
  - `testHealthReflectsHeartbeat` — heartbeat thiếu ⇒ 1; sau `--once` ⇒ 0; `touch` lùi mtime 120 s với `--max-age=60` ⇒ 1.
- [ ] **Step 3:** `php -l bin/worker.php`; regression `tests/Integration/Outbox/` + `tests/Integration/Hold/SchedulerCliTest.php`.

### Task 4: Compose dev + `.env.example` + notices

**Files:** Modify 12, 13, 14.

- [ ] **Step 1:** `compose.yaml`: service `mailpit` (D9, profile `dev`) và `worker` (D10, profile `dev`); cập nhật comment đầu file (danh sách service). Không đổi `app`/`db`/`scheduler`.
- [ ] **Step 2:** `.env.example`: khối `CINEMA_MAIL_DSN=` (comment: dev để trống ⇒ Mailpit; production bắt buộc, dạng `smtp://user:pass@host:587`), `CINEMA_MAIL_FROM=` (mặc định), `CINEMA_APP_URL=` (comment link trong thư).
- [ ] **Step 3:** `THIRD-PARTY-NOTICES.md` mục "Composer dependencies (runtime)" (bảng gói/bản/license từ Task 1 Step 4, ghi "không phân phối mã nguồn trong repo; `vendor/` cài qua Composer") + "Docker image: axllent/mailpit <tag> (MIT, nguồn)".
- [ ] **Step 4 (chỉ validate, không lifecycle):** `docker compose config --quiet` ⇒ exit 0; `docker compose --profile dev config --services` ⇒ có `worker`, `mailpit`; `docker compose config --services` (không profile) ⇒ **không** có hai service đó; tương tự `compose.verify.yaml -p ... --profile mail config --services` có `mailpit`, không có `worker`. Không chạy `config` không `--quiet`.

---

## Verification (writer, trước bàn giao)

| Gate | Lệnh / kiểm | Đạt khi |
|---|---|---|
| P1 | Script đọc-only như M5a1 P1 (env verify, identity DB, outbox GROUP BY status) | đúng server UUID, outbox 0 dòng |
| V1 | `php -l` mọi PHP trong manifest | 0 lỗi |
| V2 | Targeted: `tests/Unit/Mail/`, `tests/Integration/Mail/`, `tests/Integration/Outbox/` | `OK` |
| V3 | Regression: `tests/Integration/Payment/`, `tests/Integration/Hold/SchedulerCliTest.php`, `tests/Unit/Bin/` | `OK` |
| V4 | Full suite **hai lần liên tiếp**, tuần tự, `--do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete` | hai `OK (...)` cùng số, 0 skip |
| V5 | Lặp P1 sau V4 | outbox 0 dòng |
| V6 | SHA256 host = container cho mọi file manifest (trừ plan); `git diff --check`; `git status --short`; `graphify update .` | khớp, exit 0 |

Bàn giao thêm vào **cuối plan này** mục "Bàn giao M5a2 — writer Codex": snapshot đầu, output R1/R2 nguyên văn (exit + dòng chính), bảng RED/GREEN, V1–V6, `composer licenses` tóm tắt, tag + digest Mailpit và nguồn xác minh, nhánh D4 đã chọn và lý do, phần chưa kiểm. Writer **dừng trước review**.

## Gates của Opus

| Gate | Nội dung | Đạt khi |
|---|---|---|
| G1 | Trước writer: tạo branch `feature/m5a2-mail-transport-worker` từ `d376264` (duyệt) | `git rev-parse HEAD` = `d376264` trên branch mới |
| G3 | Review độc lập read-only (phiên Codex mới mỗi vòng) | PASS |
| G4 | Trên stack dev (duyệt riêng: `docker compose --profile dev up -d mailpit worker`): đặt 1 đơn guest qua fake payment ⇒ Mailpit UI `127.0.0.1:8025` có **đúng 1** thư, subject/mã đơn đúng, link dạng `/bookings/view#token=`; outbox `sent`; log `worker` chỉ có dòng bộ đếm. Dọn dữ liệu demo theo bài học Phiên 67 (tham chiếu vòng booking ↔ attempt). | người dùng xác nhận + Opus kiểm DB |
| G2 | Sau G3 + G4 và người dùng duyệt: C1 `feat(mail): add SMTP mailer, outbox worker CLI and Mailpit (M5a2)` (16 path, stage từng path); C2 TASKS 10.1 ✅ + HANDOFF (gồm lệnh start verify mới có `--profile mail`) | blob staged = working tree; `git diff --cached --check` sạch |

## Rủi ro và giới hạn đã biết

- `vendor/` dùng chung: sau R1, stack dev cũng thấy thư viện mới ngay (bind mount). Stack dev chưa dùng tới cho tới G4.
- Mailpit verify trong profile `mail`: sau khi khởi động lại máy, lệnh start verify phải kèm `--profile mail`, nếu không test Mailpit fail (cố ý fail, không skip). HANDOFF và memory cập nhật lệnh ở C2.
- Không `pcntl`: `docker stop` worker giữa lúc gửi ⇒ lease hết, gửi lại (at-least-once, đã chấp nhận). PHP chạy PID 1 không có handler SIGTERM ⇒ `docker stop` chờ hết grace 10 s rồi SIGKILL — chấp nhận, giống `scheduler`.
- D4 có thể rơi vào nhánh dự phòng (`timeout` ⇒ `transport`) tùy API Symfony; chỉ ảnh hưởng `last_error`.
- Worker thiếu `CINEMA_APP_KEYS` ở dev ⇒ exit 2 và compose khởi động lại liên tục; G4 cần `.env` có khóa (Opus kiểm khi chạy G4, không in giá trị).

## Self-review

- **Spec coverage:** roadmap M5a phần còn lại sau M5a1: `SymfonyMailer` (Task 2), `bin/worker.php outbox` (Task 3), compose `worker` + `mailpit` profile `dev` (Task 4), Q8 dependency + notices (Task 1, 4), timeout < lease (Task 2, D3), acceptance "Mailpit nhận đúng 1 email/đơn" (Task 3 + G4). E01 SMTP thật lỗi ⇒ retry (Task 3 `testWorkerOnceRetriesWhenSmtpRefuses`).
- **Placeholder scan:** hai điểm phụ thuộc phiên bản (D3 API timeout, D5 biến Mailpit) có điều kiện dừng rõ, không để writer tự đoán.
- **Type consistency:** `fromConfig(array, string, string)` dùng thống nhất ở Task 2 và Task 3; `runOnce` giới hạn 1..50 khớp `--limit=1..50`.


## Bàn giao M5a2 — writer Codex

**Trạng thái:** Task 1 đạt. Task 2 dừng tại Step 4, một assertion còn đỏ. Opus cần chốt cách đối chiếu ID trước Task 3.

- Branch `feature/m5a2-mail-transport-worker`, HEAD `d3762647b2ce8ef8dbfc487cfe7afa47d0b1d461`. SHA256 plan đầu lượt `1c14bf0628f415c96afb2e0dffdeb9d73a29078534c16fe4386b38152e541b63`. Cả ba khớp snapshot đã duyệt.
- Harness `vendor/bin/phpunit --do-not-cache-result` trong verify app, pin `CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84`. Đã dùng hướng dẫn `tdd`, `run-tests`, `verification-before-completion`, các bước đọc và sửa theo phạm vi `AGENTS.md` 6.1.

### Task 1 và R1

P0 exit 0. `composer show --direct` báo `phpunit/phpunit 10.5.66 The PHP Unit Testing framework.` Kết quả `php -m` lọc được `ctype`, `curl`, `iconv`, `mbstring`.

`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app composer require "symfony/mailer:^7.4" --no-interaction` exit 0, một lần. Các dòng chính nguyên văn.

```text
./composer.json has been updated
Running composer update symfony/mailer
Lock file operations: 40 installs, 0 updates, 0 removals
  - Locking phpunit/phpunit (10.5.67)
  - Locking symfony/mailer (v7.4.22)
Writing lock file
Installing dependencies from lock file (including require-dev)
Package operations: 14 installs, 1 update, 0 removals
  - Upgrading phpunit/phpunit (10.5.66 => 10.5.67): Extracting archive
  - Installing symfony/mailer (v7.4.22): Extracting archive
Generating optimized autoload files
No security vulnerability advisories found.
```

R1 tạo lockfile mới và tự chọn PHPUnit 10.5.67 theo ràng buộc `^10.5` hiện có. `git check-ignore composer.lock` exit 1. `composer validate --no-check-publish` exit 0, `./composer.json is valid`. `composer show symfony/mailer` exit 0, `versions : * v7.4.22`.

`composer licenses --no-dev --format=json` exit 0. Bảng lấy từ `dependencies` của output Composer.

| Gói | Bản | License |
|---|---|---|
| `doctrine/lexer` | `3.0.3` | MIT |
| `egulias/email-validator` | `4.0.4` | MIT |
| `psr/container` | `2.0.2` | MIT |
| `psr/event-dispatcher` | `1.0.0` | MIT |
| `psr/log` | `3.0.2` | MIT |
| `symfony/deprecation-contracts` | `v3.8.1` | MIT |
| `symfony/event-dispatcher` | `v8.1.5` | MIT |
| `symfony/event-dispatcher-contracts` | `v3.8.1` | MIT |
| `symfony/mailer` | `v7.4.22` | MIT |
| `symfony/mime` | `v8.1.10` | MIT |
| `symfony/polyfill-intl-idn` | `v1.43.0` | MIT |
| `symfony/polyfill-intl-normalizer` | `v1.43.0` | MIT |
| `symfony/polyfill-mbstring` | `v1.43.3` | MIT |
| `symfony/service-contracts` | `v3.8.1` | MIT |

Full suite Task 1 Step 5 sau R1 chạy đúng một lần với các cờ V4. Exit 0.

```text
OK (2145 tests, 32193 assertions)
```

### R2, D3–D5

Mailpit `axllent/mailpit:v1.33.0@sha256:9b3a463be15354c0f0eba91697d80e3e0d8a5623ef0e627cacc836bc17fd5231`. Tag phát hành 31/10/2026 và là bản stable mới nhất đủ 14 ngày tại 18/11/2026. `docker buildx imagetools inspect axllent/mailpit:v1.33.0` exit 0, digest là OCI image index. D5 được xác minh ở code đọc biến môi trường của đúng tag. [Release](https://github.com/axllent/mailpit/releases/tag/v1.33.0) · [D5](https://github.com/axllent/mailpit/blob/v1.33.0/cmd/root.go#L297-L305) · [MIT](https://github.com/axllent/mailpit/blob/v1.33.0/LICENSE)

`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail up -d mailpit` exit 0, một lần. Các dòng chính nguyên văn.

```text
 Image axllent/mailpit:v1.33.0@sha256:9b3a463be15354c0f0eba91697d80e3e0d8a5623ef0e627cacc836bc17fd5231 Pulling
 Image axllent/mailpit:v1.33.0@sha256:9b3a463be15354c0f0eba91697d80e3e0d8a5623ef0e627cacc836bc17fd5231 Pulled
 Container cbcancelapiverify20261030a-mailpit-1 Created
 Container cbcancelapiverify20261030a-mailpit-1 Started
```

`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail ps mailpit` exit 0. Probe `http://mailpit:8025/api/v1/info` từ app verify exit 0.

```text
NAME                                   IMAGE                                                                                             COMMAND      SERVICE   CREATED          STATUS                    PORTS
cbcancelapiverify20261030a-mailpit-1   axllent/mailpit:v1.33.0@sha256:9b3a463be15354c0f0eba91697d80e3e0d8a5623ef0e627cacc836bc17fd5231   "/mailpit"   mailpit   18 seconds ago   Up 17 seconds (healthy)   1025/tcp, 1110/tcp, 8025/tcp
HTTP 200
Version v1.33.0
```

- D3 đạt qua source vendor `EsmtpTransport.php:29`, `SmtpTransport.php:52`, `Stream/SocketStream.php:37` và ca socket timeout. `SocketStream::initialize()` áp timeout khi kết nối và khi thiết lập stream.
- D4 dùng `transport` cho timeout. `Stream/AbstractStream.php:32,76–87` giữ socket đọc ở `$out` protected và ném `TransportException` chung khi `timed_out`. `Stream/SocketStream.php:154–159` chuyển cảnh báo kết nối thành cùng lớp, phần mã `$errno` không được gắn vào exception. Không phân loại theo chuỗi message.

### RED và GREEN

| Ca | RED nguyên văn | GREEN hoặc kết quả mới nhất |
|---|---|---|
| Config, chín ca unit | Exit 1. `Tests: 9, Assertions: 9, Failures: 9.` | Exit 0. `OK (9 tests, 12 assertions)` |
| Socket im lặng và cổng từ chối | Exit 1. `Tests: 2, Assertions: 6, Failures: 2.` | Exit 0. `OK (2 tests, 10 assertions)` |
| SMTP thật, gửi HTML/text và từ chối người nhận | Exit 1. `Tests: 2, Assertions: 15, Failures: 2.` | Chạy cả file exit 1. `Tests: 4, Assertions: 26, Failures: 1.` |
| SMTP thật, riêng ca từ chối 5xx | Trong RED phía trên, kỳ vọng `rejected`, thực tế `transport`. | Exit 0. `OK (1 test, 4 assertions)` |
| Worker CLI | Chưa chạy. | Chưa chạy. |

RED config lần đầu exit 2 với 1 lỗi kiểm lớp chưa tồn tại. Đã sửa assertion của ca dev và chạy lại trước khi viết adapter, kết quả RED chính thức có chín failure tại assertion. RED socket thất bại ở assertion loại `MailerException`. RED SMTP thật thất bại ở `assertNotNull` cho ID gửi và `assertSame` cho `rejected`.

### Điểm dừng Task 2 Step 4

Ca `testSendsHtmlAndTextToMailpit` qua các assertion về đúng một thư, subject, from, to, tên có dấu, HTML/text và ID khác null. Assertion cuối tại `tests/Integration/Mail/SymfonyMailerTest.php:71` còn đỏ. Hai ca Mailpit chạy `finally` để xóa theo ID đã đối chiếu địa chỉ ngẫu nhiên của riêng test.

```text
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'6da145b724dc0d8725e9856a9c882d47@example.com'
+'3OCTD8PyaC5gQflUFLhiRP'
```

Global Constraints yêu cầu adapter trả `SentMessage::getMessageId()`. Symfony 7.4.22 cập nhật giá trị này từ phản hồi SMTP 250 sau DATA. Mailpit 1.33.0 giữ hai giá trị khác nhau. Trường `MessageID` từ header thư và trường `ID` dùng cho bản ghi Mailpit. Task 2 Step 4 đang so sánh giá trị SMTP với `MessageID`. Đã xin duyệt điều chỉnh assertion sang trường `ID`, giữ hợp đồng adapter. [Symfony Mailer](https://github.com/symfony/mailer/blob/v7.4.22/Transport/Smtp/SmtpTransport.php#L238-L244) · [Mailpit SMTP](https://github.com/axllent/mailpit/blob/v1.33.0/internal/smtpd/main.go#L55-L69) · [Mailpit lưu bản ghi](https://github.com/axllent/mailpit/blob/v1.33.0/internal/smtpd/main.go#L129-L142) · [Mailpit API v1.33.0](https://github.com/axllent/mailpit/blob/v1.33.0/server/ui/api/v1/swagger.json)

### P1 và V1–V6 tại lúc dừng

P1 chạy bằng PHP CLI nhận script chỉ đọc qua stdin. Exit 0, output nguyên văn.

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
status_groups=0
old_pending_or_processing=0
```

| Gate | Kết quả |
|---|---|
| V1 | `php -l` exit 0 cho 5/5 file PHP đã tạo tại Task 2. File PHP Task 3 còn chờ. |
| V2 | Config và socket đạt. Ca Mailpit gửi còn đỏ ở ID. Outbox targeted chưa chạy trong V2. |
| V3 | Chưa chạy regression sau thay đổi. |
| V4 | Chưa chạy hai lượt cuối. Baseline sau R1 đã đạt ở trên. |
| V5 | Chưa chạy postflight sau V4. |
| V6 | Hash host/container khớp 9/9 path Task 1–2. `git diff --check` exit 0. `graphify update .` trong sandbox exit 1 không có output, chạy lại qua quyền đã duyệt exit 0 với `Incremental: re-extracting 5 of 310 scanned files that changed since the last build.` và `Code graph updated.` Có cảnh báo `config/mail.php` không sinh symbol. |

SHA256 host và container tại lúc dừng.

```text
ee3f4a1a9b9ec55dbd1b680b81c700621172ba1cf5c0d97a2175df1d52a6ab41  composer.json
a13d9c27d9b2f4b058f8509c85160bd5acac10e62422baab48df0a565ea31cc8  composer.lock
71cbac8a37040b88566baca204779088a76d06c5a87c06fb4c4820a5933f29ed  .gitignore
2d4f92c92438134038d3dd2f8de000418559e37537d6c37aed49fa6630a15b3d  config/mail.php
cc4f83132759f6895f0b4a3cbf8c8a96d29e96374a62761b3780275f754b5dc6  app/Services/Mail/SymfonyMailer.php
b37e330fe86464b2354591e3d72a0612c7be60777c339f00c3585661b10a78b3  compose.verify.yaml
9827e977c88be84dea0cf3a6929c2fa8c71b156134b5cececd877240b008c5ee  tests/Support/MailpitClient.php
456bcf12f160be56a7bf5ad33ed42b2da237bc9008cb76642ccc79aa86cfd40f  tests/Unit/Mail/SymfonyMailerConfigTest.php
54194f09d4abc1a1dcfde7331d9896b9efce6d863ec80b51bb386ea22eb431e0  tests/Integration/Mail/SymfonyMailerTest.php
```

`git status --short` tại lúc dừng.

```text
 M .gitignore
 M AGENTS.md
 M compose.verify.yaml
 M composer.json
 M docs/ai-tooling.md
?? .agents/skills/run-tests/
?? .claude/
?? app/Services/Mail/
?? composer.lock
?? config/mail.php
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5a2-mail-transport-worker.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
?? tests/Integration/Mail/
?? tests/Support/MailpitClient.php
?? tests/Unit/Mail/
```

Phần còn chờ gồm sửa assertion đã xin duyệt, Task 3–4, các gate writer còn thiếu, review độc lập, G4, commit và đóng batch. Mailpit verify vẫn đang chạy theo R2.


### Quyết định bổ sung cho Task 2 Step 4

Người dùng duyệt đối chiếu `providerMessageId` trực tiếp với trường `ID` của Mailpit. `SmtpTransport.php:173,243` của Symfony 7.4.22 lấy ID hàng đợi từ phản hồi SMTP 250 và gán vào `SentMessage`. Hợp đồng adapter tiếp tục trả `SentMessage::getMessageId()`. Đã đổi assertion trong `testSendsHtmlAndTextToMailpit`; GREEN chờ lượt PHPUnit được duyệt mới. [Symfony Mailer v7.4.22](https://github.com/symfony/mailer/blob/v7.4.22/Transport/Smtp/SmtpTransport.php#L171-L174)


### Lượt 2 — hoàn tất kiểm chứng writer M5a2

Branch `feature/m5a2-mail-transport-worker`, HEAD `d3762647b2ce8ef8dbfc487cfe7afa47d0b1d461`. SHA256 plan đầu lượt `1eb062af722dd1aac9e488678c58a21ac966617260554952635cb6e9277becc5`. Đối chiếu 8/8 hash Task 1–2 theo bảng lúc dừng và hash mới của `tests/Integration/Mail/SymfonyMailerTest.php` là `bdf4138c8918b80443558d9c5615a77ffe7c35ff924941f4a878274f56685c89`. Lượt 2 dùng dependency và container Mailpit từ R1/R2. Probe `/api/v1/info` exit 0.

```text
HTTP 200
Version v1.33.0
```

Writer đã triển khai D12, CLI worker theo D6–D8 và cấu hình profile dev theo D9–D10. `.env.example` có các biến mail và URL. Notices ghi 14 gói runtime MIT và image Mailpit đã ghim. Ca SMTP dùng địa chỉ ngẫu nhiên và cleanup bằng ID của thư thuộc người nhận fixture.

### RED và GREEN đến cuối lượt 2

`vendor/bin/phpunit --do-not-cache-result` trong verify `app` với UUID đã pin là harness TDD. Các ca CLI chạy qua `ProcessRunnerTrait` và kết nối DB fixture đã được kiểm identity.

| Ca | RED nguyên văn | GREEN nguyên văn |
|---|---|---|
| Cấu hình adapter, chín ca unit | Exit 1. `Tests: 9, Assertions: 9, Failures: 9.` | Exit 0. `OK (9 tests, 12 assertions)` |
| Socket im lặng và cổng từ chối | Exit 1. `Tests: 2, Assertions: 6, Failures: 2.` | Exit 0. `OK (2 tests, 10 assertions)` |
| Mailpit gửi và từ chối 5xx | Exit 1. `Tests: 2, Assertions: 15, Failures: 2.` | Exit 0. Cả file sau khi đối chiếu `ID` theo quyết định đã duyệt trả `OK (4 tests, 26 assertions)` |
| Mailpit riêng ca từ chối 5xx | `Failed asserting that two strings are identical.` Kỳ vọng `rejected`, thực tế `transport`. | Exit 0. `OK (1 test, 4 assertions)` ở lượt trước |
| Worker CLI đầy đủ | Exit 1. `Tests: 10, Assertions: 199, Failures: 10.` | Exit 0. `OK (10 tests, 272 assertions)` |

RED Worker CLI diễn ra trước khi tạo `bin/worker.php`. Năm bộ tham số sai và ca production thiếu DSN cùng báo `Failed asserting that 1 is identical to 2.`. Ca gửi Mailpit, retry, kiểm vệ sinh log và heartbeat cùng báo `Failed asserting that 1 is identical to 0.` tại assertion mã thoát của tiến trình. Ca vệ sinh log đạt các assertion về email, mã booking, token, DSN và key spec ở GREEN.

D12 trước khi thêm ca CLI, `tests/Integration/Outbox/` exit 0 với `OK (27 tests, 691 assertions)`. Task 3 Step 3 lint `bin/worker.php` exit 0. Regression tuần tự Outbox và Scheduler CLI cùng exit 0 với `OK (37 tests, 963 assertions)` và `OK (5 tests, 120 assertions)`.

### Task 4 — Compose

Các nhóm lệnh dùng `docker compose [ -f compose.verify.yaml -p cbcancelapiverify20261030a ] [ --profile dev|mail ] config --quiet|--services`. Kết quả nguyên văn.

```text
config --quiet dev mặc định
exit=0
config --services dev mặc định
db
app
scheduler
exit=0
config --quiet dev profile dev
exit=0
config --services dev profile dev
db
scheduler
mailpit
worker
app
exit=0
config --quiet verify mặc định
exit=0
config --services verify mặc định
db
app
exit=0
config --quiet verify profile mail
exit=0
config --services verify profile mail
db
mailpit
app
exit=0
```

### P1, V1–V6

P1 trước test DB và V5 ngay sau lượt V4 thứ hai chạy cùng script PHP chỉ đọc. Mỗi lượt exit 0 và cùng output nguyên văn.

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
status_groups=0
old_pending_or_processing=0
```

V1 chạy `php -l` từng path dưới đây. Exit 0.

```text
No syntax errors detected in config/mail.php
No syntax errors detected in app/Services/Mail/SymfonyMailer.php
No syntax errors detected in tests/Support/MailpitClient.php
No syntax errors detected in tests/Unit/Mail/SymfonyMailerConfigTest.php
No syntax errors detected in tests/Integration/Mail/SymfonyMailerTest.php
No syntax errors detected in bin/worker.php
No syntax errors detected in tests/Integration/Outbox/WorkerCliTest.php
No syntax errors detected in tests/Integration/Outbox/OutboxFixtureTrait.php
```

V2 và V3 chạy riêng từng path với cờ `--do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete`.

| Gate | Path | Exit | Tổng kết PHPUnit nguyên văn |
|---|---|---|---|
| V2 | `tests/Unit/Mail/` | 0 | `OK (9 tests, 12 assertions)` |
| V2 | `tests/Integration/Mail/` | 0 | `OK (4 tests, 26 assertions)` |
| V2 | `tests/Integration/Outbox/` | 0 | `OK (37 tests, 963 assertions)` |
| V3 | `tests/Integration/Payment/` | 0 | `OK (201 tests, 3980 assertions)` |
| V3 | `tests/Integration/Hold/SchedulerCliTest.php` | 0 | `OK (5 tests, 120 assertions)` |
| V3 | `tests/Unit/Bin/` | 0 | `OK (69 tests, 247 assertions)` |

V4 chạy full suite mặc định hai lần liên tiếp trên cùng verify app, cùng các cờ V2/V3. Hai lượt đều có 0 skip.

```text
V4 run 1
Time: 08:26.182, Memory: 74.00 MB
OK (2168 tests, 32503 assertions)
V4 run 1 exit=0
V4 run 2
Time: 08:32.743, Memory: 74.00 MB
OK (2168 tests, 32503 assertions)
V4 run 2 exit=0
```

V6 `Get-FileHash -Algorithm SHA256` trên host và `sha256sum` trong verify app cùng exit 0. Toàn bộ 15/15 cặp khớp.

```text
ee3f4a1a9b9ec55dbd1b680b81c700621172ba1cf5c0d97a2175df1d52a6ab41  composer.json
a13d9c27d9b2f4b058f8509c85160bd5acac10e62422baab48df0a565ea31cc8  composer.lock
71cbac8a37040b88566baca204779088a76d06c5a87c06fb4c4820a5933f29ed  .gitignore
2d4f92c92438134038d3dd2f8de000418559e37537d6c37aed49fa6630a15b3d  config/mail.php
cc4f83132759f6895f0b4a3cbf8c8a96d29e96374a62761b3780275f754b5dc6  app/Services/Mail/SymfonyMailer.php
b37e330fe86464b2354591e3d72a0612c7be60777c339f00c3585661b10a78b3  compose.verify.yaml
9827e977c88be84dea0cf3a6929c2fa8c71b156134b5cececd877240b008c5ee  tests/Support/MailpitClient.php
456bcf12f160be56a7bf5ad33ed42b2da237bc9008cb76642ccc79aa86cfd40f  tests/Unit/Mail/SymfonyMailerConfigTest.php
bdf4138c8918b80443558d9c5615a77ffe7c35ff924941f4a878274f56685c89  tests/Integration/Mail/SymfonyMailerTest.php
2babcf6473fe48e344da2d51abb60fdc3f370af4fb7e718cb4ee6efc259f54aa  bin/worker.php
19133ab5fc262c57be3b1021138aa37a5891cf0678f9bac3fb6d1b2babd496b4  tests/Integration/Outbox/WorkerCliTest.php
d23a4351b2d26bd3db77e42af8376df538e8fa33f11ce092ad5d428dfb95d5d5  compose.yaml
882e046a3f3b8e5d7ce5bb415ced8752aac17a5481796a7c66e2d22934ba5374  .env.example
6b1f190de3dd1f8a2f0819a76ac2c6ee39a4467c8795df6493691823080a8db4  THIRD-PARTY-NOTICES.md
caf8eca949b228fc0a56331ea1de35a57036a87e4fb4e9b62f8b6ee4fa728bea  tests/Integration/Outbox/OutboxFixtureTrait.php
```

`git diff --check` exit 0. `git status --short` exit 0. Git sandbox báo cảnh báo CRLF đã có với `.gitignore` và `AGENTS.md`, cùng cảnh báo quyền đọc global ignore. Output của status.

```text
 M .env.example
 M .gitignore
 M AGENTS.md
 M THIRD-PARTY-NOTICES.md
 M compose.verify.yaml
 M compose.yaml
 M composer.json
 M docs/ai-tooling.md
 M tests/Integration/Outbox/OutboxFixtureTrait.php
?? .agents/skills/run-tests/
?? .claude/
?? app/Services/Mail/
?? bin/worker.php
?? composer.lock
?? config/mail.php
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5a2-mail-transport-worker.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
?? tests/Integration/Mail/
?? tests/Integration/Outbox/WorkerCliTest.php
?? tests/Support/MailpitClient.php
?? tests/Unit/Mail/
```

`graphify update .` chạy AST-only, exit 0. Các dòng chính nguyên văn.

```text
Updating code graph in . (no LLM needed)...
[graphify watch] Incremental: re-extracting 3 of 311 scanned files that changed since the last build.
[graphify watch] Rebuilt: 5036 nodes, 16416 edges, 198 communities
Code graph updated. For doc/paper/image changes run /graphify --update in your AI assistant.
```

Đã dùng hướng dẫn `tdd`, `run-tests`, `verification-before-completion` và quy tắc phạm vi `AGENTS.md` 6.1. Bằng chứng runtime ở trên đến từ PHPUnit trên verify stack. Writer bàn giao ở HEAD đầu lượt. Review độc lập G3, thử nghiệm dev G4, Git mutation G2 và đóng batch thuộc lượt Opus.

## Sửa review M5a2 — vòng 1

### Snapshot đầu

Branch `feature/m5a2-mail-transport-worker`, HEAD `d3762647b2ce8ef8dbfc487cfe7afa47d0b1d461`. SHA256 plan trước khi nối mục này là `f37625f18231c95e34cefc0c7a71512038dfc17733af622dccc6f241ecc755a0`. Host và verify app cùng khớp 15/15 hash V6 lượt 2. Git index rỗng.

### Thay đổi đã duyệt

- **F1.** Subprocess trong `WorkerCliTest` lấy `CINEMA_DB_HOST` và `CINEMA_DB_PORT` theo cùng biến env và fallback `db:3306` như PDO cha. `CINEMA_DB_NAME` giữ `cinema_booking_test`.
- **F2.** `config/mail.php` đặt mặc định 8 giây theo Q-M5a2-5 sửa đổi. Adapter giữ validation 1–60 giây và ghi rõ đây là timeout mỗi thao tác socket. Ước tính khoảng 12 lần chờ cho đường SMTP gồm NOOP, greeting, EHLO hai lần, STARTTLS, AUTH tối đa ba bước, MAIL, RCPT, DATA và ACK cuối DATA. Với mặc định, 12 × 8 = 96 giây so với lease 120 giây. Đây là ước tính, chưa có deadline tổng được cưỡng chế. Unit test dùng 30 giây làm dữ liệu hợp lệ của adapter, không assert mặc định của file config.
- **F4.** Thêm unit test dùng DSN `smtp://` có cổng không hợp lệ và bí mật fixture ngẫu nhiên. Ca này kiểm loại exception, bí mật vắng mặt và đúng thông báo đã lọc.
- **H.** Worker gọi `runOnce(1)` tối đa `$limit` lần, ghi heartbeat ngay sau mỗi lần gọi, dừng vòng khi không claim được thư và gom bộ đếm thành một dòng. Tick rỗng vẫn ghi heartbeat rồi ngủ 5 giây trong chế độ chạy lặp. Compose dev dùng `--max-age=150`.

### Rủi ro còn lại theo quyết định Opus

- **F3.** Writer ngoài giao thức advisory lock có thể enqueue giữa guard và claim của subprocess trên cùng verify DB. Assertion stdout chính xác phát hiện bộ đếm sai sau sự kiện trong các ca có kiểm đầu ra. Verify không có worker nền và scheduler nằm trong profile riêng.
- **F5.** `config/app.php` nằm ngoài manifest vòng sửa. Biểu thức `?:` vẫn coi `CINEMA_APP_ENV='0'` như cấu hình development.

### RED và GREEN

Harness `vendor/bin/phpunit --do-not-cache-result` chạy trong verify app `cbcancelapiverify20261030a`, với `CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84`, PHPUnit 10.5.67 và PHP 8.4.13.

| Ca | RED | GREEN |
|---|---|---|
| F4 | Exit 1. `Tests: 1, Assertions: 3, Failures: 1.` Tạm ném lại exception vendor ở catch. Assertion nhận `The mailer DSN is invalid.` thay vì `Cấu hình transport mail không hợp lệ.` | Exit 0. `OK (1 test, 3 assertions)` sau khi khôi phục byte gốc. |
| H | Exit 1. `Tests: 1, Assertions: 25, Failures: 1.` Với đường dẫn heartbeat bị chặn, assertion thư thứ hai chưa được claim báo `Failed asserting that 1 is identical to 0.` | Exit 0. `OK (1 test, 37 assertions)`. Sau khi mở lại đường dẫn, `--once --limit=2` claim hai thư còn lại, in một dòng tổng và health exit 0. |

SHA256 `app/Services/Mail/SymfonyMailer.php` trước đột biến F4 và sau khi khôi phục cùng là `cc4f83132759f6895f0b4a3cbf8c8a96d29e96374a62761b3780275f754b5dc6`. Sau GREEN F4, file chỉ thêm comment của F2. Với H, lần RED đầu kiểm nhầm trạng thái `dead` của event chưa hỗ trợ ngay ở lần thử đầu. Đã sửa test để kiểm số lần claim và chạy lại RED trên worker cũ trước khi đổi mã production.

### P1, V1, V2, V4 và V5

P1 trước test DB và V5 ngay sau full suite thứ hai dùng cùng script PHP chỉ đọc, kiểm env, DB/account/version/server UUID rồi đọc hai thống kê outbox. Hai lượt exit 0 và cho cùng output.

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
status_groups=0
old_pending_or_processing=0
```

V1 chạy `php -l` từng file PHP trong manifest, 8/8 exit 0. V2 và V4 chạy với `--do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete`. Hai full suite chạy tuần tự trên cùng snapshot, không truyền path hoặc filter.

| Gate | Bộ test | Exit | Kết quả nguyên văn |
|---|---|---|---|
| V2 | `tests/Unit/Mail/` | 0 | `OK (10 tests, 15 assertions)` |
| V2 | `tests/Integration/Mail/` | 0 | `OK (4 tests, 26 assertions)` |
| V2 | `tests/Integration/Outbox/` | 0 | `OK (38 tests, 1000 assertions)` |
| V4 lượt 1 | Full suite mặc định | 0 | `OK (2170 tests, 32543 assertions)` |
| V4 lượt 2 | Full suite mặc định | 0 | `OK (2170 tests, 32543 assertions)` |

Hai lượt full suite có 0 skip. Compose dev mặc định và `--profile dev` đều exit 0 với `config --quiet` và `config --services`. Service mặc định gồm `db`, `app`, `scheduler`. Bật profile dev thêm `mailpit` và `worker`.

### V6 và phạm vi bàn giao

SHA256 cuối vòng khớp host và verify app 15/15. Dấu `*` đánh dấu sáu file đổi từ snapshot đầu.

```text
ee3f4a1a9b9ec55dbd1b680b81c700621172ba1cf5c0d97a2175df1d52a6ab41  composer.json
a13d9c27d9b2f4b058f8509c85160bd5acac10e62422baab48df0a565ea31cc8  composer.lock
71cbac8a37040b88566baca204779088a76d06c5a87c06fb4c4820a5933f29ed  .gitignore
7fdb87449e0854c2c0f9e5475e842ca13c9f6229e22112405c5bd01b82fc62e9  config/mail.php  *
74f14d6ccce9d9b4f28c847c5020aae36b817a0ece9035fbb1579c1ee6b0751a  app/Services/Mail/SymfonyMailer.php  *
b37e330fe86464b2354591e3d72a0612c7be60777c339f00c3585661b10a78b3  compose.verify.yaml
9827e977c88be84dea0cf3a6929c2fa8c71b156134b5cececd877240b008c5ee  tests/Support/MailpitClient.php
ba3f62a3c409d1543862c13413d38a70e97bf313e8839a6dcfc127ce7bb39edc  tests/Unit/Mail/SymfonyMailerConfigTest.php  *
bdf4138c8918b80443558d9c5615a77ffe7c35ff924941f4a878274f56685c89  tests/Integration/Mail/SymfonyMailerTest.php
28f82b8da2267d12a72d883de5f21d8b1fd15092414129396b05740e1926a81d  bin/worker.php  *
05aad601eaaa857661b5deba03fa83d0c230ec139da4ce55d896be2fa6c45434  tests/Integration/Outbox/WorkerCliTest.php  *
31296129c76414bcc1773eaa9b1694e090fa917fa84f57cba59e4e3b07f5eba6  compose.yaml  *
882e046a3f3b8e5d7ce5bb415ced8752aac17a5481796a7c66e2d22934ba5374  .env.example
6b1f190de3dd1f8a2f0819a76ac2c6ee39a4467c8795df6493691823080a8db4  THIRD-PARTY-NOTICES.md
caf8eca949b228fc0a56331ea1de35a57036a87e4fb4e9b62f8b6ee4fa728bea  tests/Integration/Outbox/OutboxFixtureTrait.php
```

`git diff --check` exit 0, có cảnh báo chuẩn hóa CRLF đã hiện ở đầu vòng cho `.gitignore` và `AGENTS.md`. Sáu file sửa đều UTF-8, LF cuối file, không BOM và không có khoảng trắng cuối dòng. `graphify update .` AST-only trong sandbox exit 1 rỗng. Lần chạy lại với quyền đã duyệt exit 0, trích lại 4/311 file, dựng graph 5038 node và 16423 cạnh, có cảnh báo `config/mail.php` không sinh symbol.

`git status --short` cuối vòng exit 0, khớp đầu vòng. HEAD giữ nguyên và index rỗng.

```text
 M .env.example
 M .gitignore
 M AGENTS.md
 M THIRD-PARTY-NOTICES.md
 M compose.verify.yaml
 M compose.yaml
 M composer.json
 M docs/ai-tooling.md
 M tests/Integration/Outbox/OutboxFixtureTrait.php
?? .agents/skills/run-tests/
?? .claude/
?? app/Services/Mail/
?? bin/worker.php
?? composer.lock
?? config/mail.php
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5a2-mail-transport-worker.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
?? tests/Integration/Mail/
?? tests/Integration/Outbox/WorkerCliTest.php
?? tests/Support/MailpitClient.php
?? tests/Unit/Mail/
```

Đã dùng `receiving-code-review`, `tdd`, `run-tests` và `verification-before-completion`. Chưa đo thời lượng SMTP chậm đầu-cuối, chưa chạy G4 trên dev. Writer dừng để bàn giao cho review độc lập. Commit và đóng batch chờ các gate của Opus.

## Sửa review M5a2 — vòng 2

### Snapshot đầu

Branch `feature/m5a2-mail-transport-worker`, HEAD `d3762647b2ce8ef8dbfc487cfe7afa47d0b1d461`, index rỗng. Host và verify app đều khớp 15/15 SHA256 ở bảng cuối vòng sửa 1. SHA256 của plan trước khi nối mục này là `a53c98e3dee58faecaecfbbd4af29e21bc74150ec4bbb48e4fb8dffd2d22ecd6`.

### Phạm vi F2

- `config/mail.php` giảm mặc định `timeout_seconds` từ 8 xuống 5 giây. `SymfonyMailer.php` cập nhật một dòng comment. Adapter tiếp tục kiểm giá trị 1–60 giây và gọi cùng API đặt timeout.
- Đường STARTTLS với một kết nối mới có 4 lượt phản hồi greeting/EHLO/STARTTLS/EHLO, tối đa 10 lượt AUTH/RSET trên đường thành công qua bốn cơ chế mặc định, rồi 4 lượt MAIL/RCPT/DATA/ACK cuối DATA. Symfony thử tối đa ba cơ chế thất bại kèm RSET trước khi cơ chế thứ tư thành công. Cộng kết nối TCP và bắt tay TLS được khoảng 20 thao tác. Theo ước tính danh nghĩa, 20 × 5 giây = 100 giây so với lease 120 giây. Timeout áp cho từng thao tác socket. Đây là ước tính của đường gửi đã nêu và chưa có deadline tổng cho SMTP.
- Test hiện có truyền timeout qua fixture nên không cần cập nhật assertion. Phép đối chiếu byte khôi phục riêng từng dòng cũ cho kết quả khớp SHA256 đầu lượt của cả hai file PHP.

### P1, V1, targeted, V4 và V5

PHP lint cho `config/mail.php` và `app/Services/Mail/SymfonyMailer.php` đều exit 0. PHPUnit 10.5.67 chạy trong verify app `cbcancelapiverify20261030a`, PHP 8.4.13, với `--do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete`.

| Lượt | Phạm vi | Exit | Tổng kết nguyên văn |
|---|---|---|---|
| Targeted | `tests/Unit/Mail/` | 0 | `OK (10 tests, 15 assertions)` |
| Targeted | `tests/Integration/Mail/` | 0 | `OK (4 tests, 26 assertions)` |
| Targeted | `tests/Integration/Outbox/WorkerCliTest.php` | 0 | `OK (11 tests, 309 assertions)` |
| V4 lượt 1 | Full suite mặc định | 0 | `OK (2170 tests, 32543 assertions)` |
| V4 lượt 2 | Full suite mặc định | 1 | `Tests: 2170, Assertions: 32543, Failures: 1.` |

Hai full suite chạy liên tiếp tuần tự. Lượt 1 mất 08:47.542, lượt 2 mất 08:42.961. Lượt 2 thất bại ở `ShowtimeControllerTest::testSeatsPageDoesNotEnableSelectionForNonAvailableStatus`, `tests/Unit/Controllers/ShowtimeControllerTest.php:313`. Assertion tìm chuỗi `55` trên toàn HTML để kiểm `hold_id`. Trong output lỗi, chuỗi này xuất hiện trong giờ chiếu `15:55 18/11/2026`. Fixture tính giờ chiếu từ thời gian hiện tại. V4 chưa đạt điều kiện hai lượt cùng `OK`. Hai lượt đã dùng hết phạm vi PHPUnit được duyệt cho full suite.

P1 trước PHPUnit và V5 sau full suite lượt 2 chạy cùng script chỉ SELECT, có cùng output và cùng exit 0.

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
status_groups=0
old_pending_or_processing=0
```

### V6 và bàn giao

SHA256 host và verify app khớp 15/15. Dấu `*` chỉ hai file đổi trong vòng này.

```text
ee3f4a1a9b9ec55dbd1b680b81c700621172ba1cf5c0d97a2175df1d52a6ab41  composer.json
a13d9c27d9b2f4b058f8509c85160bd5acac10e62422baab48df0a565ea31cc8  composer.lock
71cbac8a37040b88566baca204779088a76d06c5a87c06fb4c4820a5933f29ed  .gitignore
f5800731be9d4d7ed4cfe7bebc8dbdb59b6ec28ac904a807582a28d76d74751c  config/mail.php  *
87e194fd2abc70dd1335f8543c20ae643cf40efea6ed12ba8fbccde93271897f  app/Services/Mail/SymfonyMailer.php  *
b37e330fe86464b2354591e3d72a0612c7be60777c339f00c3585661b10a78b3  compose.verify.yaml
9827e977c88be84dea0cf3a6929c2fa8c71b156134b5cececd877240b008c5ee  tests/Support/MailpitClient.php
ba3f62a3c409d1543862c13413d38a70e97bf313e8839a6dcfc127ce7bb39edc  tests/Unit/Mail/SymfonyMailerConfigTest.php
bdf4138c8918b80443558d9c5615a77ffe7c35ff924941f4a878274f56685c89  tests/Integration/Mail/SymfonyMailerTest.php
28f82b8da2267d12a72d883de5f21d8b1fd15092414129396b05740e1926a81d  bin/worker.php
05aad601eaaa857661b5deba03fa83d0c230ec139da4ce55d896be2fa6c45434  tests/Integration/Outbox/WorkerCliTest.php
31296129c76414bcc1773eaa9b1694e090fa917fa84f57cba59e4e3b07f5eba6  compose.yaml
882e046a3f3b8e5d7ce5bb415ced8752aac17a5481796a7c66e2d22934ba5374  .env.example
6b1f190de3dd1f8a2f0819a76ac2c6ee39a4467c8795df6493691823080a8db4  THIRD-PARTY-NOTICES.md
caf8eca949b228fc0a56331ea1de35a57036a87e4fb4e9b62f8b6ee4fa728bea  tests/Integration/Outbox/OutboxFixtureTrait.php
```

`git diff --check` exit 0, có cảnh báo chuẩn hóa CRLF đã có ở `.gitignore` và `AGENTS.md`. `graphify update .` trong sandbox exit 1, không có output. Lần chạy lại ngoài sandbox exit 0, có cảnh báo `config/mail.php` không sinh symbol.

```text
[graphify watch] Incremental: re-extracting 2 of 311 scanned files that changed since the last build.
[graphify watch] No code-graph topology changes detected; outputs left untouched.
Code graph updated.
```

`git status --short` exit 0 và khớp danh sách đầu lượt. Git sandbox báo quyền đọc global ignore. HEAD giữ nguyên, index rỗng.

```text
 M .env.example
 M .gitignore
 M AGENTS.md
 M THIRD-PARTY-NOTICES.md
 M compose.verify.yaml
 M compose.yaml
 M composer.json
 M docs/ai-tooling.md
 M tests/Integration/Outbox/OutboxFixtureTrait.php
?? .agents/skills/run-tests/
?? .claude/
?? app/Services/Mail/
?? bin/worker.php
?? composer.lock
?? config/mail.php
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5a2-mail-transport-worker.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
?? tests/Integration/Mail/
?? tests/Integration/Outbox/WorkerCliTest.php
?? tests/Support/MailpitClient.php
?? tests/Unit/Mail/
```

Writer đã áp dụng `receiving-code-review`, `run-tests` và `verification-before-completion`. Dừng ở bàn giao writer với V4 chưa đạt. Review độc lập và G4 chưa thực hiện trong lượt này.

## Sửa review M5a2 — vòng 3

### Snapshot đầu

Branch `feature/m5a2-mail-transport-worker`, HEAD `d3762647b2ce8ef8dbfc487cfe7afa47d0b1d461`. Index rỗng. SHA256 host và verify app cùng khớp 15/15 bảng vòng 2. SHA256 plan trước khi nối mục này là `c7e43e63a1d851fc65810a0c739df39e17372cf38faba077fafb344a4d8f9d0a`.

### Sửa F2 theo quyết định đã duyệt

- `SymfonyMailer::fromConfig()` gọi `setRestartThreshold(PHP_INT_MAX)` ngay sau `setTimeout()`. Worker bỏ đường QUIT rồi mở lại phiên SMTP ngay trong `send()` sau mỗi 100 thư. Ping threshold và mặc định `timeout_seconds = 5` giữ nguyên.
- Lệch D4 đã duyệt. Bỏ cam kết timeout chặn tổng thời gian một lần `send()` dưới lease 120 giây. Timeout áp cho từng thao tác socket. AUTH dự phòng, kết nối lại sau NOOP và vòng đọc phản hồi nhiều dòng trong `SmtpTransport::getFullResponse()` vẫn có thể kéo dài lần gửi. Vượt lease có thể gửi trùng, được chấp nhận theo at-least-once. Chặn cứng cần bộ hẹn giờ bên ngoài như `pcntl_alarm`, còn là việc cần làm. Phân loại lỗi D4 giữ nguyên.
- `SymfonyMailerConfigTest` kiểm `SmtpTransport::$restartThreshold` bằng Reflection. Đối chiếu trong bộ nhớ khôi phục đúng cả hai hash vòng 2 khi bỏ riêng các dòng sửa vòng 3.

### RED, GREEN, lint và các suite

Harness `vendor/bin/phpunit --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete`, PHPUnit 10.5.67 trên PHP 8.4.13 trong verify app `cbcancelapiverify20261030a`, UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`. RED và GREEN chạy `tests/Unit/Mail/ --filter testDevWithoutDsnDefaultsToMailpit`. RED chỉ có assertion mới và GREEN chạy sau khi thêm lệnh đặt ngưỡng.

RED exit 1. Output lỗi nguyên văn.

```text
There was 1 failure:

1) App\Tests\Unit\Mail\SymfonyMailerConfigTest::testDevWithoutDsnDefaultsToMailpit
Failed asserting that 100 is identical to 9223372036854775807.

/var/www/html/tests/Unit/Mail/SymfonyMailerConfigTest.php:32

FAILURES!
Tests: 1, Assertions: 3, Failures: 1.
```

`php -l` cho `app/Services/Mail/SymfonyMailer.php` và `tests/Unit/Mail/SymfonyMailerConfigTest.php` đều exit 0.

| Lượt | Exit | Tổng kết nguyên văn |
|---|---:|---|
| GREEN, ca đã lọc | 0 | `OK (1 test, 3 assertions)` |
| `tests/Unit/Mail/` | 0 | `OK (10 tests, 16 assertions)` |
| `tests/Integration/Mail/` | 0 | `OK (4 tests, 26 assertions)` |
| `tests/Integration/Outbox/WorkerCliTest.php` | 0 | `OK (11 tests, 309 assertions)` |
| V4 lượt 1, full suite mặc định | 0 | `OK (2170 tests, 32544 assertions)` |
| V4 lượt 2, full suite mặc định | 0 | `OK (2170 tests, 32544 assertions)` |

Hai lượt V4 chạy liên tiếp và tuần tự. Lượt 1 mất 08:38.992, lượt 2 mất 08:31.088. Cả hai đạt tiêu chí V4.

### P1 và V5

P1 trước RED và V5 sau full suite lượt 2 đều exit 0. Cùng script PHP chỉ đọc kiểm env verify, tài khoản DB và UUID đã ghim trước khi đọc hai thống kê outbox. Output nguyên văn của cả hai lượt.

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_PORT=3306
CINEMA_DB_NAME=cinema_booking_test
{"db_name":"cinema_booking_test","db_user":"cinema_app@%","version":"8.4.11","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84"}
status_groups=0
old_pending_or_processing=0
```

### SHA256 và trạng thái cuối

Host và verify app khớp 15/15 SHA256 sau V5. Dấu `*` đánh dấu hai file PHP thay đổi so với vòng 2.

```text
ee3f4a1a9b9ec55dbd1b680b81c700621172ba1cf5c0d97a2175df1d52a6ab41  composer.json
a13d9c27d9b2f4b058f8509c85160bd5acac10e62422baab48df0a565ea31cc8  composer.lock
71cbac8a37040b88566baca204779088a76d06c5a87c06fb4c4820a5933f29ed  .gitignore
f5800731be9d4d7ed4cfe7bebc8dbdb59b6ec28ac904a807582a28d76d74751c  config/mail.php
5f011c08efc654e472806dcca89207b8d63d0faefe28dc7ea1a85f7fd1162420  app/Services/Mail/SymfonyMailer.php  *
b37e330fe86464b2354591e3d72a0612c7be60777c339f00c3585661b10a78b3  compose.verify.yaml
9827e977c88be84dea0cf3a6929c2fa8c71b156134b5cececd877240b008c5ee  tests/Support/MailpitClient.php
d639fb0bf903859ad0e65d781f9a6b89424ddba0c3057b1bcec31399356ce170  tests/Unit/Mail/SymfonyMailerConfigTest.php  *
bdf4138c8918b80443558d9c5615a77ffe7c35ff924941f4a878274f56685c89  tests/Integration/Mail/SymfonyMailerTest.php
28f82b8da2267d12a72d883de5f21d8b1fd15092414129396b05740e1926a81d  bin/worker.php
05aad601eaaa857661b5deba03fa83d0c230ec139da4ce55d896be2fa6c45434  tests/Integration/Outbox/WorkerCliTest.php
31296129c76414bcc1773eaa9b1694e090fa917fa84f57cba59e4e3b07f5eba6  compose.yaml
882e046a3f3b8e5d7ce5bb415ced8752aac17a5481796a7c66e2d22934ba5374  .env.example
6b1f190de3dd1f8a2f0819a76ac2c6ee39a4467c8795df6493691823080a8db4  THIRD-PARTY-NOTICES.md
caf8eca949b228fc0a56331ea1de35a57036a87e4fb4e9b62f8b6ee4fa728bea  tests/Integration/Outbox/OutboxFixtureTrait.php
```

`git diff --check` exit 0. Git báo cảnh báo chuẩn hóa CRLF có sẵn ở `.gitignore` và `AGENTS.md`. Hai file PHP untracked được kiểm riêng UTF-8, LF, không BOM và không có khoảng trắng cuối dòng.

`graphify update .` trong sandbox exit 1, output rỗng. Lần chạy lại ngoài sandbox exit 0, trích lại 2/311 file và dựng graph 5039 node, 16424 cạnh, 195 community.

`git status --short` exit 0 và khớp snapshot đầu. Git sandbox báo quyền đọc global ignore. Branch và HEAD giữ nguyên, index rỗng.

```text
 M .env.example
 M .gitignore
 M AGENTS.md
 M THIRD-PARTY-NOTICES.md
 M compose.verify.yaml
 M compose.yaml
 M composer.json
 M docs/ai-tooling.md
 M tests/Integration/Outbox/OutboxFixtureTrait.php
?? .agents/skills/run-tests/
?? .claude/
?? app/Services/Mail/
?? bin/worker.php
?? composer.lock
?? config/mail.php
?? docs/plans/2026-10-18-wave1-seed.md
?? docs/plans/2026-10-19-wave4-payments-tickets-operations.md
?? docs/plans/2026-10-19-wave5-identity-auth-foundation.md
?? docs/plans/2026-11-04-m1-booking-pending-payment.md
?? docs/plans/2026-11-04-mvp-completion-roadmap.md
?? docs/plans/2026-11-18-m5a2-mail-transport-worker.md
?? scripts/audit_auth_rate_limits_schema.php
?? scripts/create_phase2.php
?? scripts/repair_auth_rate_limits_schema.php
?? tests/Integration/Mail/
?? tests/Integration/Outbox/WorkerCliTest.php
?? tests/Support/MailpitClient.php
?? tests/Unit/Mail/
```

Writer dùng `receiving-code-review`, `tdd`, `run-tests` và `verification-before-completion`. Dừng ở bàn giao trước review độc lập.

## Sửa review M5a2 — vòng 4 (Opus)

Review vòng 4 (read-only): hành vi F2 đạt theo quyết định lệch D4; còn 1 finding P3 — dòng `shortcut:` ở `SymfonyMailer.php` tách giới hạn và điều kiện nâng cấp ra hai dòng, trái mẫu AGENTS.md 6.1. Người dùng duyệt Opus sửa trực tiếp (chỉ comment), không mở review vòng 5.

- Thay ba dòng comment bằng hai dòng; dòng `shortcut:` chứa cả giới hạn (send() không có deadline tổng: AUTH dự phòng, reconnect sau NOOP, phản hồi nhiều dòng) và điều kiện nâng cấp (pcntl_alarm khi cần chặn cứng). Không đổi code.
- Bằng chứng chỉ comment đổi: thay ngược hai dòng mới bằng ba dòng cũ trên nội dung file mới (UTF-8 không BOM, LF) ⇒ SHA256 `5f011c08efc654e472806dcca89207b8d63d0faefe28dc7ea1a85f7fd1162420`, trùng hash vòng 3.
- File mới: CR=0, không BOM, LF cuối file. `php -l` trong verify app exit 0 (`No syntax errors detected`). SHA256 host = container `d18554ed1f12b081652e5ea817a12cc8a2328e0f6013293ee9bf9c8601d189af  app/Services/Mail/SymfonyMailer.php`.
- Không chạy lại PHPUnit (thay đổi chỉ là comment). 14 path còn lại giữ nguyên hash bảng cuối vòng 3.
