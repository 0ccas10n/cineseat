# F1a — Idempotency nguyên tử (TASKS 13.1) Implementation Plan — r3

> **Cho agent thực thi:** một batch: 5 slice TDD làm tuần tự (S1 → S5), rồi S6 đóng batch (docs + full verification). Bước dùng checkbox (`- [ ]`). Docker/migration/PHPUnit/Git mutation cần người dùng duyệt **trong lượt** (AGENTS.md 6.2). Mọi lệnh PHP chạy trong container `app` của verify stack, kèm `-e CINEMA_VERIFY_SERVER_UUID=<uuid>` và `MSYS_NO_PATHCONV=1` khi gọi từ Git Bash. Không commit giữa slice; hai commit (C1 code, C2 docs đóng task) chỉ sau khi Codex APPROVED và người dùng duyệt (mục "Commit").

**Goal:** `POST /api/holds` có header `Idempotency-Key`: gửi lại cùng key + cùng payload trả lại đúng hold cũ (không gia hạn), khác payload ⇒ 409, đang xử lý ⇒ 409; key bị bỏ dở (crash, commit không xác định) chỉ được tiếp quản sau khi lease hết hạn, và chủ lease cũ không thể ghi đè kết quả của chủ mới.

**Architecture:** `IdempotencyService::claim()` chạy transaction ngắn riêng (commit trước business tx) để giành/tiếp quản hàng `idempotency_keys` với `lease_token` 16 byte ngẫu nhiên (fencing token) và `lease_until` = DB now + 30 s. `complete()` là câu ghi **cuối** trong business transaction của `HoldService::create`, điều kiện `lease_token = :mine`; lệch ⇒ `StaleIdempotencyLease` ⇒ rollback toàn bộ, nên resource và completion luôn cùng một commit. `fail()` chỉ gọi sau rollback với lỗi 4xx xác định.

**Tech Stack:** PHP 8.4 thuần MVC, PDO MySQL 8.4 InnoDB (READ COMMITTED như HoldService), PHPUnit 10.5, verify stack `compose.verify.yaml`.

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục "F1a — Idempotency nguyên tử"; `docs/integration-plan.md` ca H04; `docs/database-design.md` dòng `idempotency_keys` (mục bảng) + đoạn "Actor scope của idempotency dựa ID nội bộ ổn định"; TASKS 13.1.

## Delta r3 (sửa theo Codex review r2)

| Finding | Sửa ở đâu |
|---|---|
| 1. Bỏ auto-retry 1213 | D7 viết lại; mục "Transaction helper" không còn vòng lặp: exception ⇒ `rollBack()` xác nhận **chỉ khi** `inTransaction()` còn true, không còn tx thì không gọi `rollBack()`; rồi ném lại ⇒ controller 503. Giữ `COMMIT_OUTCOME_UNKNOWN` ≠ `ROLLBACK_FAILED`. S2 Step 2: xoá 3 test retry, thay bằng 4 test "1213/1205 không retry, không để tx mở, không tạo row" (gồm nhánh tx đã bị server rollback). Fault seam thêm `rollbackCallCount()` và chế độ `serverRollback`. S3 `testTwoConcurrentClaimsSameKeyOneWins` chấp nhận bên thua là `in_progress` **hoặc** 1213 ném lên. S5 `testClaimFailureIs503WithoutBusinessWrite` inject 1 lần. |
| 2. Allowlist legacy phẳng | Mục Git: tập **A18** liệt kê đúng 18 file (hash chỉ theo danh sách, không glob thư mục); `.claude/settings.local.json` chỉ kiểm status có chọn path (`??`/`!!`) + `git ls-files` rỗng, không đọc/hash; G1/G2 so **toàn bộ** `git status --porcelain=v1 -uall` (19+q dòng trước, 44+q dòng sau). |
| 2b. Status gate theo `q` động (r3.1) | `SL_CODE` lấy ở G1 và phải giữ nguyên qua G1–G3; `q = 1` nếu `??`, `q = 0` nếu `!!`; mọi tập kỳ vọng thêm đúng dòng `?? .claude/settings.local.json` khi `q = 1`. Số dòng: G1 19+q, G2 44+q, sau C1 20+q, sau C2 18+q. Vẫn không đọc/hash file settings. |
| 3. G3 fail-closed | G3 viết lại: ghim branch/HEAD/index + blob đã review (R1/R2) ⇒ stage đúng path ⇒ kiểm staged manifest (name-status) + blob (`ls-files -s`) + `diff --cached --check` ⇒ commit ⇒ hậu kiểm parent, manifest commit (`diff-tree`), blob (`ls-tree`), index = HEAD, preserve A18 + settings.local; cho cả C1 và C2. Lệch ở bất kỳ bước nào ⇒ dừng, không tự sửa. |

## Delta r2 (sửa theo Codex review r1)

| Finding | Sửa ở đâu |
|---|---|
| 1. Replay theo trạng thái hiện tại | D5 viết lại: hold còn sống ⇒ status đã lưu (201/200); hết hạn (đã dọn hoặc chưa dọn) ⇒ 410 `hold_expired`; `released` ⇒ 200; `seat_ids` là trạng thái hiện tại, có thể rỗng. S4: `replay()` trả trạng thái hiệu lực, không quyết HTTP; thêm test sau release và sau cleanup thật (`expireDueHolds`). S5: thêm test HTTP 200/410 tương ứng. |
| 2. Crash test phải có business write thật | S2 `testCrashBeforeBusinessCommitAllowsTakeoverOnlyAfterLease` và `testCompletionRollsBackWithBusinessTx` khóa suất, tạo hold, gán ghế thật rồi `complete()` rồi rollback; so toàn row `seat_holds` + `showtime_seats` với snapshot. S3 worker `crash-mid-business` làm cùng chuỗi rồi chết không commit. |
| 3. Fault seam + behavioral test cho 503 | Thêm seam chỉ ở tầng test: `tests/Support/FaultInjectingPdo.php` + `FaultInjectingStatement.php` (PDO subclass inject qua `new Database(null, $pdo)` sẵn có — **không** đổi production). S5: `testCommitOutcomeUnknownDoesNotCallFail` (key vẫn `processing`, token không đổi, retry trước hạn ⇒ 409 `request_in_progress`, sau hạn ⇒ takeover) + `testLostCommitAckThenRetryReplays`. Bỏ ghi chú "chỉ pin ở unit". |
| 4. Transaction helper claim/fail | Mục mới "Transaction helper của claim/fail": commit ACK, rollback xác nhận, rollback failure, commit unknown. *(Phần "deadlock 1213 retry đúng 1 lần" của r2 đã bị thay ở r3: không retry.)* `IdempotencyStateException` thay bằng `IdempotencyException` có `reason()`. S2 thêm 8 test D7/helper dùng fault seam. |
| 5. Git preflight/postflight | Mục mới "Git preflight / postflight" với tập `git status` chính xác trước/sau, hash legacy, kiểm index rỗng; thêm G1–G3 vào verification manifest. |
| 6. Thành phần commit | Mục "Commit": C1 = 24 path (code/test/migration + `database-design.md` + plan này); C2 = `TASKS.md` + `HANDOFF.md`; lệnh kiểm staged set trước mỗi commit. |

## Global Constraints

- Migration: `database/migrations/2026_11_04_008_idempotency_lease_token.{up,down}.sql` (regex tên của `bin/migrate.php`: `^\d{4}(_\d{2}){2}_\d{3}_[a-z0-9_]+\.(up|down)\.sql$`; 008 dành cho F1a, 009 cho fake provider M2a).
- Cột mới: `idempotency_keys.lease_token BINARY(16) NULL DEFAULT NULL`. Down: DROP cột.
- `lease_until` = `UTC_TIMESTAMP(6) + INTERVAL 30 SECOND`; `expires_at` = `UTC_TIMESTAMP(6) + INTERVAL 24 HOUR`. Mọi mốc thời gian lấy từ DB, không dùng đồng hồ PHP.
- Header `Idempotency-Key`: 8–128 ký tự `[A-Za-z0-9_-]` (regex `/\A[A-Za-z0-9_-]{8,128}\z/D`).
- `actor_scope_hash` = `hash('sha256', 'session:' . user_sessions.id, true)` (32 byte); `key_hash` = `hash('sha256', $key, true)`; `request_hash` = `hash('sha256', <payload canonical JSON>, true)`.
- `route` cho hold = `'POST /api/holds'`; `resource_type` = `'seat_hold'`.
- Mã lỗi: cùng key khác payload ⇒ 409 `idempotency_key_reused`; đang xử lý ⇒ 409 `request_in_progress`; key sai dạng ⇒ 422 `invalid_idempotency_key`; replay hold hết hạn ⇒ 410 `hold_expired`.
- Replay không kéo dài TTL hold (`expires_at`, `hard_expires_at`), không ghi `seat_holds`/`showtime_seats`, không đổi `idempotency_keys.expires_at` (H04).
- Thứ tự khóa business tx giữ nguyên: showtime → seat_holds → showtime_seats → **idempotency_keys cuối cùng**. Claim tx chỉ khóa đúng một hàng `idempotency_keys`.
- Response public không chứa id nội bộ (`hold_id`, `session_id`, idempotency `id`, `lease_token`).
- Seam lỗi chỉ nằm trong `tests/Support/`; production không thêm interface/hook để test.
- Comment tiếng Việt, tên tiếng Anh; PSR-12; file mới mở đầu bằng comment mục đích.

## Quyết định cần người dùng/Codex duyệt (roadmap chưa chốt)

| # | Câu hỏi | Đề xuất của plan | Lý do |
|---|---|---|---|
| D1 | Header bắt buộc cho `POST /api/holds`? | **Tuỳ chọn.** Không có header ⇒ luồng cũ y nguyên (UQ một-hold-active vẫn tự idempotent). Có header sai dạng ⇒ 422. JS `public/assets/js` **không** sửa ở F1a. | Giữ nguyên `HoldApiTest` và UI hiện có; M1 (`POST /api/bookings`) và M2a mới bắt buộc header. shortcut: JS giữ ghế chưa gửi key, cần thêm khi làm UI checkout M1c. |
| D2 | Retry cùng key + cùng payload sau `failed`? | **Cho claim lại** (`failed` → `processing`, token mới), không replay lỗi. | `fail()` chỉ dùng cho 4xx đã rollback, không có resource; schema không lưu body lỗi. Mục đích của `fail` là nhả lease ngay thay vì bắt client chờ 30 s. |
| D3 | Key đã qua `expires_at` (24 h)? | **Reset** hàng đó thành claim mới (request_hash mới, resource NULL, token mới). | UQ không cho chèn hàng thứ hai; key hết hạn coi như chưa từng dùng. |
| D4 | Thêm CHECK `(status = 'processing') = (lease_token IS NOT NULL)`? | **Không** ở F1a. | Roadmap chỉ yêu cầu thêm cột. `Wave4Test` là test duy nhất chèn `idempotency_keys`, cả 2 chỗ đều `completed` không token ⇒ CHECK không làm vỡ test cũ; không thêm chỉ để giữ phạm vi. Takeover dùng `<=>` nên đúng cả với token NULL. Nếu Codex muốn siết: thêm vào cùng câu ALTER 008 + test `testProcessingWithoutTokenRejected`. |
| D5 | Response khi replay (r2)? | Dựng từ **trạng thái hiện tại** của hold (chỉ đọc), header `Idempotent-Replayed: true` ở mọi nhánh: **(a)** hold `active` và `expires_at > DB now` ⇒ status HTTP = `http_status` đã lưu (201/200), `outcome` = `created`/`existing` theo status đó, `hold.seat_ids` = ghế đang gán; **(b)** hold `expired`, hoặc `active` mà `expires_at <= DB now` (chưa được dọn) ⇒ 410 `{ok:false, error:'hold_expired'}`, không ghi; **(c)** hold `released` ⇒ 200, `outcome` theo status đã lưu, `hold.status = 'released'`, `hold.seat_ids = []` (trạng thái hiện tại). `consumed` (chưa xảy ra ở F1a, thuộc M1) xử lý như (c); M1 xem lại. | Schema chỉ lưu tham chiếu resource, không lưu body. 410 trùng mã mà API hold dùng cho hold hết hạn; `released` không phải lỗi của request gốc. |
| D6 | Response khi chủ lease cũ bị `StaleIdempotencyLease`? | 409 `request_in_progress`, **không** gọi `fail`. | Đã có request khác giữ key. |
| D7 (r3) | Deadlock/lock wait trong claim/fail tx? | **Không retry tự động.** 1213 và 1205 xử lý như mọi exception khác của work: đóng tx an toàn (mục "Transaction helper") rồi ném lên ⇒ controller 503 `service_unavailable` (claim) hoặc `error_log` + giữ 4xx gốc (fail). Client retry cùng key là đường phục hồi. | Ít nhánh hơn; claim tx không có side effect ngoài hàng key, nên lỗi ⇒ 503 + client retry vẫn an toàn. Có test 1213/1205 không retry (S2). |
| D8 | Payload canonical cho hold? | `json_encode(['showtime_id' => int, 'seat_ids' => sort(list<int>)])` (sắp xếp, **không** khử trùng). | `HoldService` coi `[b,a]` và `[a,b]` là cùng tập; danh sách có trùng vẫn khác hash và bị service từ chối 422. |

## Review Focus

1. **Client gửi lại sau khi hold đã hết hạn/đã release** — replay không hồi sinh hold, không gán lại ghế; hết hạn ⇒ 410, release ⇒ 200 `released` với `seat_ids` rỗng. Test: `testReplayAfterExpiryCleanupIs410`, `testReplayOfUnsweptExpiredHoldIs410`, `testReplayAfterReleaseIs200Released` (S5) + bản service ở S4.
2. **Request thứ hai tới đúng lúc request đầu đang commit** — request hai chờ khóa rồi thấy `completed` ⇒ replay, không tạo hold thứ hai. Test: `testTakeoverBlocksOnInFlightCompletionThenReplays` (S3).
3. **Hai tab/hai session dùng cùng chuỗi key** — key thuộc actor scope; session khác không replay được hold người khác. Test: `testSameKeyDifferentSessionIsIndependent` (S5).
4. **Lỗi 4xx xác định (ghế bận) rồi thử lại cùng key sau khi ghế trống** — không kẹt 409 30 s. Test: `testDefiniteFailureReleasesKeyForRetry` (S5).
5. **Commit không xác định (503)** — không gọi `fail`; key giữ `processing` cùng token; retry trước hạn ⇒ 409; sau hạn ⇒ takeover; nếu commit thật đã thành công ⇒ replay. Test: `testCommitOutcomeUnknownDoesNotCallFail`, `testLostCommitAckThenRetryReplays` (S5, fault seam).

---

## Transaction boundary, fencing và recovery (tham chiếu cho mọi slice)

```
Controller.create
 ├─ parse body (422 invalid_request) → parse header (422 invalid_idempotency_key) — CHƯA chạm DB idempotency
 ├─ TX1 claim (helper ngắn, connection của request)                 ← commit trước TX2
 │    INSERT … ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)       (X-lock hàng key, không S→X upgrade)
 │    SELECT … , UTC_TIMESTAMP(6) AS db_now … FOR UPDATE
 │    quyết định: claimed | replay | conflict | in_progress (bảng dưới)
 ├─ replay ⇒ HoldService::replay() → map D5 (201/200/410) ; conflict/in_progress ⇒ 409 ; KHÔNG chạy TX2
 ├─ TX2 business = HoldService::create(..., $claim)
 │    lock showtime → seat_holds → showtime_seats → insert/assign
 │    complete($pdo, id, token, 'seat_hold', holdId, 201|200)          ← câu ghi CUỐI, cùng commit
 │      UPDATE … SET status='completed', resource_*, http_status, lease_token=NULL
 │      WHERE id=? AND status='processing' AND lease_token=?  — affected≠1 ⇒ StaleIdempotencyLease
 │    commit
 └─ TX2 ném HoldException với isClientError() (đã rollback) ⇒ TX3 fail(id, token, status) — helper ngắn, fencing
    TX2 ném COMMIT_OUTCOME_UNKNOWN / ROLLBACK_FAILED / Throwable khác ⇒ KHÔNG fail, lease tự hết hạn
```

**Bảng quyết định của claim** (hàng đã khóa `FOR UPDATE`, `db_now` đọc trong cùng câu SELECT):

| Điều kiện (xét theo thứ tự) | Hành động | Kết quả |
|---|---|---|
| hàng vừa chèn (`lease_token` = token mới của mình) | — | `claimed{id, leaseToken}` |
| `expires_at <= db_now` | reset: request_hash mới, status `processing`, resource/http NULL, token mới, lease mới, expires_at mới | `claimed` (D3) |
| `request_hash` ≠ hash mới | không ghi | `conflict` |
| `completed` | không ghi | `replay{resourceType, resourceId, httpStatus}` |
| `failed` | `UPDATE … SET status='processing', lease_token=:new, lease_until=…, http_status=NULL WHERE id=? AND status='failed'` | `claimed` (D2) |
| `processing` và `lease_until > db_now` | không ghi | `in_progress` |
| `processing` và (`lease_until <= db_now` hoặc NULL) | takeover: `UPDATE … SET lease_token=:new, lease_until=… WHERE id=? AND status='processing' AND lease_token <=> :old AND (lease_until IS NULL OR lease_until <= UTC_TIMESTAMP(6))` | affected = 1 ⇒ `claimed` (cùng id, token mới); khác 1 ⇒ `IdempotencyException::INCONSISTENT_STATE` ⇒ 503 |

**Vì sao an toàn:**
- *Fencing:* mỗi lần claim/takeover sinh token mới; chỉ người cầm token hiện tại `complete`/`fail` được. Chủ cũ bị takeover ⇒ `complete` affected 0 ⇒ rollback resource của chính nó.
- *Crash trước commit TX2:* InnoDB rollback khi connection đóng ⇒ hold/ghế không đổi, hàng key vẫn `processing` với token cũ; retry trước `lease_until` ⇒ `in_progress`, sau ⇒ takeover.
- *Commit TX2 không xác định:* key giữ token cũ (không `fail`); nếu commit thật đã ghi thì key `completed` ⇒ retry là replay; nếu chưa ghi ⇒ như crash.
- *Takeover khi chủ cũ đang commit:* `complete` của chủ cũ giữ X-lock hàng key tới commit; claim mới `FOR UPDATE` phải chờ ⇒ thấy `completed` ⇒ replay.
- *Không đảo thứ tự khóa:* TX1 chỉ khóa hàng key và đã commit trước TX2; trong TX2 hàng key bị khóa sau mọi khóa nghiệp vụ.
- *Giới hạn đã biết:* business tx có thể chờ khóa showtime tới `innodb_lock_wait_timeout` (mặc định 50 s) > lease 30 s ⇒ có thể bị takeover giữa chừng; fencing bảo đảm chỉ một bên commit, bên kia nhận 409. shortcut: lease 30 s cố định, đo lại ở M8 O04.

## Transaction helper của claim/fail (r3)

`IdempotencyService` có một helper riêng `private function shortTransaction(string $operation, callable $work): mixed`, dùng cho `claim` và `fail` (không dùng cho `complete`, vốn chạy trong tx của caller). Chạy **đúng một lần, không retry**:

```
nếu pdo->inTransaction() ⇒ LogicException (caller đang mở tx; chưa chạm gì)
exec 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'; beginTransaction()
try: result = work()
catch Throwable e:
    nếu pdo->inTransaction():
        rollBack() — phải trả true; ném hoặc false ⇒ IdempotencyException::ROLLBACK_FAILED
            (previous = lỗi rollback; context giữ class + message + errorInfo của e)
    ngược lại (server đã tự rollback, vd sau deadlock): KHÔNG gọi rollBack()
    ném lại e nguyên dạng   (1213, 1205, StaleIdempotencyLease, IdempotencyException::INCONSISTENT_STATE, …)
commit() — phải trả true; ném hoặc false ⇒ IdempotencyException::COMMIT_OUTCOME_UNKNOWN(previous) — không rollback thêm, không retry
return result   (commit ACK = commit() trả true)
```

- Không có nhánh nào chạy lại `work()`. Hai lỗi phân biệt rõ: `COMMIT_OUTCOME_UNKNOWN` (đã gửi commit, không biết đã ghi chưa) và `ROLLBACK_FAILED` (commit chưa gọi, không xác nhận được rollback). Cả hai ⇒ connection không dùng lại để phân giải.
- Controller: mọi lỗi của `claim` (kể cả 1213/1205, `IdempotencyException`) ⇒ 503 `service_unavailable`, business chưa chạy. Lỗi của `fail` ⇒ `error_log` + vẫn trả 4xx gốc (key tự hết lease).
- `IdempotencyException` (mẫu `HoldException::of`): reason `INCONSISTENT_STATE`, `COMMIT_OUTCOME_UNKNOWN`, `ROLLBACK_FAILED`; `reason(): string`, `context(): array`.

## Fault seam (chỉ test, r2)

- `tests/Support/FaultInjectingPdo.php` — `namespace App\Tests\Support; final class FaultInjectingPdo extends PDO` (autoload-dev `App\Tests\` → `tests/` đã có). Constructor nhận DSN/user/password như `HoldServiceRaceTest` dựng cho worker, đặt `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `ATTR_STATEMENT_CLASS => [FaultInjectingStatement::class, [$this]]`. API:
  - `failExecute(string $sqlRegex, int $times, int $driverCode, bool $serverRollback = false): void` — `$times` lần `execute()` kế tiếp có `queryString` khớp regex ném `PDOException` với `errorInfo = [<sqlstate>, $driverCode, 'injected']` (`40001` cho 1213, `HY000` cho 1205), **trước** khi gửi câu lệnh. `$serverRollback = true` ⇒ trước khi ném gọi `parent::rollBack()` để mô phỏng InnoDB đã tự rollback (sau đó `inTransaction()` = false); lần gọi này **không** tính vào `rollbackCallCount()`.
  - `executeCount(string $sqlRegex): int` — số lần `execute()` khớp regex (kể cả lần bị ném).
  - `rollbackCallCount(): int` — số lần code ứng dụng gọi `rollBack()` trên PDO này.
  - `failNextCommit(string $mode, ?callable $when = null): void` — một lần; `$when(PDO): bool` (chạy trong tx, dùng `query()`) chọn đúng commit cần lỗi. `$mode`: `rollback_then_throw` (thực sự rollback rồi ném — commit chưa ghi), `commit_then_throw` (thực sự commit rồi ném — mất ACK), `rollback_then_false` (rollback rồi trả false).
  - `failNextRollback(): void` — một lần: thực sự `parent::rollBack()` rồi ném `PDOException` (DB vẫn sạch, app thấy rollback thất bại).
- `tests/Support/FaultInjectingStatement.php` — `final class FaultInjectingStatement extends PDOStatement`, constructor **protected** (PDO yêu cầu với `ATTR_STATEMENT_CLASS`), override `execute(?array $params = null): bool` hỏi owner trước khi gọi `parent::execute`.
- Production không biết seam: chỉ truyền `new Database(null, $faultPdo)` vào service/AppContext như test hiện có đã làm với PDO thường.

---

### S1: Migration 008 — `idempotency_keys.lease_token`

**Files:**
- Create: `database/migrations/2026_11_04_008_idempotency_lease_token.up.sql`, `database/migrations/2026_11_04_008_idempotency_lease_token.down.sql`
- Modify: `docs/database-design.md` dòng `idempotency_keys` trong bảng (dòng ~109) — **sửa trước** migration
- Test: `tests/Integration/Database/IdempotencyLeaseTokenMigrationTest.php`

**Interfaces:**
- Produces: cột `idempotency_keys.lease_token BINARY(16) NULL DEFAULT NULL` (đặt `AFTER lease_until`, COMMENT tiếng Việt "fencing token của lease hiện tại").

- [ ] **Step 0: Git preflight G1** (mục "Git preflight / postflight").
- [ ] **Step 1: Sửa `database-design.md`** dòng `idempotency_keys`: thêm `lease_token BINARY(16) NULL (fencing token, đổi mỗi lần claim/takeover, NULL khi completed/failed)` sau `lease_until NULL`.
- [ ] **Step 2: Viết test** theo khung `HoldActiveSessionMigrationTest` (DB `cinema_booking_test`, DML trong transaction, rollback ở tearDown):
  - `testLeaseTokenColumnShape`: `information_schema.COLUMNS` ⇒ `COLUMN_TYPE = 'binary(16)'`, `IS_NULLABLE = 'YES'`, `COLUMN_DEFAULT IS NULL`; `ORDINAL_POSITION` = vị trí `lease_until` + 1.
  - `testLeaseTokenStoresExactSixteenBytes`: INSERT hàng `processing` với `lease_token = random_bytes(16)` ⇒ SELECT trả đúng 16 byte đó.
  - `testCompletedRowWithoutLeaseTokenStillAccepted`: INSERT `completed` không có `lease_token` (giống Wave4Test dòng ~1109) ⇒ thành công.
- [ ] **Step 3: Viết up/down.** Up: `SET time_zone = '+00:00'; ALTER TABLE idempotency_keys ADD COLUMN lease_token BINARY(16) NULL DEFAULT NULL COMMENT '…' AFTER lease_until;` + header comment theo mẫu 007 (implicit commit, giới hạn lệch metadata). Down: `ALTER TABLE idempotency_keys DROP COLUMN lease_token;` + comment "không idempotent; mất token của hàng processing — chỉ dùng dev/verify, bảng chưa có dữ liệu production".
- [ ] **Step 4: RED (cần duyệt):** chạy test **trước** khi apply ⇒ FAIL `testLeaseTokenColumnShape` (cột chưa có).
- [ ] **Step 5: Apply up (cần duyệt):** `php bin/migrate.php up` ⇒ `status` 8 applied, cuối `2026_11_04_008_idempotency_lease_token`.
- [ ] **Step 6: GREEN:** chạy lại test ⇒ PASS.
- [ ] **Step 7: Round-trip down/up (cần duyệt):** `php bin/migrate.php down --to=2026_11_03_007_seat_holds_active_session` ⇒ `status` cuối là 007; test ⇒ FAIL `testLeaseTokenColumnShape`; `php bin/migrate.php up` ⇒ 8 applied; test ⇒ PASS. Chạy lại `Wave4Test` ⇒ không đỏ thêm.

### S2: `IdempotencyService` — claim/complete/fail + transaction helper (một connection)

**Files:**
- Create: `app/Models/IdempotencyKey.php` (chỉ SQL, kế thừa `App\Core\Model`)
- Create: `app/Services/IdempotencyService.php`, `app/Services/IdempotencyClaim.php`, `app/Services/StaleIdempotencyLease.php`, `app/Services/IdempotencyException.php`
- Create: `tests/Support/FaultInjectingPdo.php`, `tests/Support/FaultInjectingStatement.php`
- Modify: `tests/Integration/Hold/HoldFixtureTrait.php` — thêm `'idempotency_keys' => 'id'` vào `BASELINE_TABLES`; `deleteOwned()` xóa `idempotency_keys WHERE actor_scope_hash IN (…)` tính từ `authSessionIds` (trước `cleanupTracked()`)
- Test: `tests/Integration/Hold/IdempotencyServiceTest.php` (dùng `HoldFixtureTrait`)

**Interfaces:**
- Produces:
  - `IdempotencyService::__construct(Database $database)`; hằng `LEASE_SECONDS = 30`, `TTL_SECONDS = 86400`, `KEY_PATTERN = '/\A[A-Za-z0-9_-]{8,128}\z/D'`.
  - `IdempotencyService::sessionScope(int $sessionId): string` ⇒ `'session:<id>'` (static).
  - `IdempotencyService::hashPayload(array $canonical): string` ⇒ sha256 nhị phân của `json_encode($canonical, JSON_THROW_ON_ERROR)` (static).
  - `IdempotencyService::claim(string $actorScope, string $route, string $key, string $requestHash): IdempotencyClaim` — `$key` thô (service tự hash, kiểm `KEY_PATTERN` ⇒ `InvalidArgumentException` trước khi chạm DB), `$requestHash` 32 byte; chạy trong `shortTransaction('claim', …)`.
  - `IdempotencyService::complete(PDO $tx, int $id, string $leaseToken, string $resourceType, int $resourceId, int $httpStatus): void` — `$tx !== $this->database->pdo()` hoặc `!$tx->inTransaction()` ⇒ `LogicException`; affected ≠ 1 ⇒ `StaleIdempotencyLease`.
  - `IdempotencyService::fail(int $id, string $leaseToken, int $httpStatus): void` — `$httpStatus` ngoài 400–499 ⇒ `InvalidArgumentException`; chạy trong `shortTransaction('fail', …)`; `UPDATE … SET status='failed', http_status=?, lease_token=NULL WHERE id=? AND status='processing' AND lease_token=?`; affected ≠ 1 ⇒ `StaleIdempotencyLease`.
  - `final class IdempotencyClaim` (readonly): `outcome` ∈ hằng `CLAIMED='claimed'`, `REPLAY='replay'`, `CONFLICT='conflict'`, `IN_PROGRESS='in_progress'`; `?int $id`, `?string $leaseToken`, `?string $resourceType`, `?int $resourceId`, `?int $httpStatus`; named constructor `claimed(int, string)`, `replay(string, int, int)`, `conflict()`, `inProgress()`.
  - `final class StaleIdempotencyLease extends RuntimeException`; `final class IdempotencyException extends RuntimeException` (mục "Transaction helper").
  - `IdempotencyKey` model: `upsertProcessing(array $row): int` (IODKU, trả id qua `LAST_INSERT_ID`), `lockById(int $id): ?array` (kèm `UTC_TIMESTAMP(6) AS db_now`), `resetExpired(...)`, `reclaimFailed(...)`, `takeOver(...)`, `markCompleted(...)`, `markFailed(...)` — mỗi hàm một câu SQL qua `Model::query()` (prepare + execute ⇒ đi qua `FaultInjectingStatement` khi test), trả `rowCount()` cho UPDATE.

- [ ] **Step 1: Viết test hành vi claim/complete/fail** (actor scope = `IdempotencyService::sessionScope($this->makeSession())`; helper test `forceLeaseExpired(int $id)` = `UPDATE idempotency_keys SET lease_until = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?`, `forceKeyExpired(int $id)` tương tự cho `expires_at`; `row(int $id)` đọc thô; `businessWriteWithRealHold(IdempotencyClaim $c, list<int> $seats): int` = trong tx đang mở: `Showtime::lockById` → `SeatHold::insertActive` → `ShowtimeSeat::assignHeld` (assert trả `count($seats)`) → `complete($pdo, $c->id, $c->leaseToken, 'seat_hold', $holdId, 201)`, trả `$holdId`; `inventorySnapshot(int $showtimeId)` = toàn row `seat_holds` + `showtime_seats` của suất, sắp theo PK):
  - `testFirstClaimCreatesProcessingRowWithLease`: outcome `claimed`; `strlen(leaseToken) === 16`; hàng `processing`, `lease_token` = token, `lease_until - db_now` ∈ [29, 31] s, `expires_at - db_now` ∈ [86399, 86401] s; `actor_scope_hash`, `key_hash` đúng sha256.
  - `testCompletedSameHashReplays`: claim → tx → `complete(pdo, id, token, 'seat_hold', 77, 201)` → commit → claim lại ⇒ `replay('seat_hold', 77, 201)`; `lease_token IS NULL`; `updated_at` không đổi sau replay.
  - `testSameKeyDifferentHashIsConflict`: claim(hashA) → claim(hashB) ⇒ `conflict`; hàng không đổi (so toàn row).
  - `testInProgressBeforeLeaseExpiryIs409`: claim → claim lại ⇒ `in_progress`; token trong DB vẫn là token đầu.
  - `testCrashBeforeBusinessCommitAllowsTakeoverOnlyAfterLease`: fixture suất 10 ghế; `$before = inventorySnapshot()`; claim(token1) → `beginTransaction()` → `businessWriteWithRealHold($claim, [s0, s1])` (assert trong tx: hold tồn tại, 2 ghế `held`) → `rollBack()` (crash trước commit) ⇒ `inventorySnapshot() === $before`; key `processing`, `lease_token` = token1, `resource_id`/`http_status` NULL; claim ⇒ `in_progress`; `forceLeaseExpired` ⇒ claim ⇒ `claimed`, cùng `id`, token2 ≠ token1; snapshot vẫn bằng `$before`.
  - `testCompletionRollsBackWithBusinessTx`: như trên nhưng lỗi xảy ra **sau** `complete()` trong cùng tx (closure ném `RuntimeException('after complete')`, test bắt rồi `rollBack()`) ⇒ snapshot bằng `$before`, key `processing` token cũ, `resource_id IS NULL`.
  - `testStaleTokenCannotCompleteOrFail`: claim(token1) → force expire → claim(token2) → `complete(..., token1, ...)` trong tx ⇒ `StaleIdempotencyLease`; `fail(id, token1, 409)` ⇒ `StaleIdempotencyLease`; hàng vẫn `processing`/token2.
  - `testCompleteRequiresOpenTransactionOnSameConnection`: `complete` khi không có tx ⇒ `LogicException`; với PDO khác (connection thứ hai) đang mở tx ⇒ `LogicException`.
  - `testFailReleasesKeyForReclaim`: claim → `fail(id, token, 409)` ⇒ hàng `failed`, `http_status` 409, `lease_token IS NULL`; claim cùng hash ⇒ `claimed` cùng id, token mới; claim khác hash trên hàng `failed` ⇒ `conflict`.
  - `testFailRejectsNonClientStatus`: `fail(id, token, 503)` ⇒ `InvalidArgumentException`, hàng không đổi.
  - `testExpiredKeyIsResetAsNewClaim`: completed → `forceKeyExpired` → claim với hash **khác** ⇒ `claimed`; hàng `processing`, `request_hash` mới, `resource_id IS NULL`, `http_status IS NULL`.
  - `testClaimInsideCallerTransactionIsRejected`: begin tx → claim ⇒ `LogicException`; `executeCount` (fault PDO) của IODKU = 0.
  - `testInvalidKeyRejectedBeforeDb`: key `'short'`, `str_repeat('a', 129)`, `'bad key!'` ⇒ `InvalidArgumentException`; số hàng `idempotency_keys` không đổi.
- [ ] **Step 2: Viết test transaction helper / D7 r3** (service dựng trên `new Database(null, $faultPdo)`; regex IODKU = `/ON DUPLICATE KEY UPDATE/`, regex fail = `/SET\s+status\s*=\s*'failed'/`; mọi test assert cuối: `$faultPdo->inTransaction() === false` và đếm hàng `idempotency_keys` của scope test bằng PDO fixture):
  - `testClaimDeadlockIsNotRetried`: `failExecute(IODKU, 1, 1213)` ⇒ `PDOException` với `errorInfo[1] === 1213`; `executeCount(IODKU) === 1`; `rollbackCallCount() === 1`; 0 hàng.
  - `testClaimLockWaitTimeoutIsNotRetried`: `failExecute(IODKU, 1, 1205)` ⇒ `PDOException` 1205; `executeCount === 1`; `rollbackCallCount() === 1`; 0 hàng.
  - `testClaimDeadlockAfterServerRollbackDoesNotCallRollback`: `failExecute(IODKU, 1, 1213, serverRollback: true)` ⇒ `PDOException` 1213 (không phải `PDOException "There is no active transaction"` hay `ROLLBACK_FAILED`); `executeCount === 1`; `rollbackCallCount() === 0`; 0 hàng.
  - `testFailDeadlockIsNotRetried`: claim bằng service trên PDO thường → `failExecute(fail regex, 1, 1213)` → `fail(id, token, 409)` trên service fault ⇒ `PDOException` 1213; `executeCount(fail regex) === 1`; hàng vẫn `processing`, `lease_token` = token cũ, `http_status IS NULL`.
  - `testRollbackFailureIsReportedNotSwallowed`: `failExecute(IODKU, 1, 1213)` + `failNextRollback()` ⇒ `IdempotencyException` reason `ROLLBACK_FAILED`, `getPrevious()` là lỗi rollback, `context()` chứa `1213`; `executeCount === 1`; 0 hàng (seam đã rollback thật).
  - `testClaimCommitFailureIsOutcomeUnknown`: `failNextCommit('rollback_then_throw')` ⇒ `IdempotencyException` `COMMIT_OUTCOME_UNKNOWN` (không phải `ROLLBACK_FAILED`); `executeCount === 1`; `rollbackCallCount() === 0`; 0 hàng. Lặp với `'rollback_then_false'` ⇒ cùng kết quả.
  - `testClaimLostCommitAckLeavesClaimedRow`: `failNextCommit('commit_then_throw')` ⇒ `COMMIT_OUTCOME_UNKNOWN`; hàng tồn tại `processing` với lease; claim lại bằng PDO thường ⇒ `in_progress`.
  - `testFailCommitFailureIsOutcomeUnknown`: claim → `failNextCommit('rollback_then_throw')` → `fail(...)` ⇒ `COMMIT_OUTCOME_UNKNOWN`; hàng vẫn `processing`, token cũ.
- [ ] **Step 3: RED (cần duyệt):** `vendor/bin/phpunit tests/Integration/Hold/IdempotencyServiceTest.php` ⇒ Error `Class "App\Services\IdempotencyService" not found` (fault seam viết trước nên lỗi là class production thiếu, không phải seam).
- [ ] **Step 4: Viết model + service + 3 class nhỏ** theo Interfaces, bảng quyết định và helper. Token = `random_bytes(16)`. Phân biệt "vừa chèn" bằng so `lease_token` của hàng đã khóa với token mới (không dựa `rowCount()` của IODKU vì phụ thuộc `MYSQL_ATTR_FOUND_ROWS`).
- [ ] **Step 5: GREEN:** chạy lại ⇒ PASS. Chạy `HoldServiceTest`, `HoldApiTest`, `HoldServiceRaceTest`, `ExpireHoldsCliTest` ⇒ vẫn PASS sau khi đổi `HoldFixtureTrait`.

### S3: Concurrency — hai connection / process

**Files:**
- Create: `tests/Support/idempotency_worker.php` (CLI test, không phải production; khung giống `hold_worker.php`)
- Test: `tests/Integration/Hold/IdempotencyRaceTest.php` (dùng `HoldFixtureTrait`, điều phối proc_open/barrier/`performance_schema.data_lock_waits` theo mẫu `HoldServiceRaceTest`)

**Interfaces:**
- Consumes: S2 `claim`, `complete`, `sessionScope`, `hashPayload`.
- Produces: worker CLI `php tests/Support/idempotency_worker.php <dsn> <user> <role> <op:claim|crash-mid-business> <actor_scope> <route> <key> <request_hash_hex> <session_id|-> <showtime_id|-> <seat_ids_csv|-> <barrier> <ready> <result>` (password từ env, không qua argv). `claim` ghi `{outcome, id, leaseTokenHex}`; `PDOException` ⇒ `{outcome:'exception', driverCode: errorInfo[1]}` (không retry). `crash-mid-business`: claim → `beginTransaction` → `Showtime::lockById` → `SeatHold::insertActive` → `ShowtimeSeat::assignHeld` → `complete(...)` → ghi `{outcome:'completed_uncommitted', id, leaseTokenHex, holdId}` → chờ file `<barrier>.die` → `exit(9)` **không commit** (connection đóng ⇒ InnoDB rollback).

- [ ] **Step 1: Viết test:**
  - `testTwoConcurrentClaimsSameKeyOneWins`: coordinator mở tx, tự IODKU hàng cùng (actor, route, key) **chưa commit**; mở barrier cho 2 worker `claim`; đợi `data_lock_waits` thấy đủ 2 worker chờ trên `idempotency_keys` (không thấy ⇒ fail "chưa có tranh chấp thật"); coordinator `ROLLBACK`. Kỳ vọng: đúng 1 `claimed`; worker còn lại là `in_progress` **hoặc** `exception` với driver code 1213 (InnoDB có thể chọn nó làm nạn nhân deadlock khi hàng chặn bị rollback; D7 r3 không retry nên lỗi được ném lên — worker ghi `{outcome:'exception', driverCode}`); không bao giờ 2 `claimed`; DB đúng 1 hàng, `lease_token` = token của worker thắng; test ghi lại nhánh nào đã xảy ra.
  - `testTakeoverBlocksOnInFlightCompletionThenReplays`: connection A (test) claim → `forceLeaseExpired` → A begin tx, `complete(..., 'seat_hold', 55, 201)` (giữ X-lock) → worker B `claim`; đợi thấy B chờ khóa hàng key → A commit ⇒ B kết quả `replay('seat_hold', 55, 201)`.
  - `testProcessCrashMidBusinessLeavesInventoryAndKeyUnchanged`: `$before = inventorySnapshot()`; worker `crash-mid-business` với ghế [s0, s1] → đọc kết quả (`completed_uncommitted`) → tạo `<barrier>.die` → đợi process thoát mã 9 ⇒ `inventorySnapshot() === $before` (không hold `holdId`, ghế `available`); key `processing`, token = token worker, `resource_id IS NULL`; claim ngay ⇒ `in_progress`; `forceLeaseExpired` ⇒ claim ⇒ `claimed`, token khác.
- [ ] **Step 2: Viết worker.** Slice này kiểm hành vi đã có ở S2 dưới tranh chấp/crash thật, nên **không có red hành vi**; lần chạy đầu thiếu worker là lỗi SETUP, không tính là red. Bằng chứng test có tác dụng: điều kiện "đủ worker chờ khóa `idempotency_keys`" phải đạt trước khi coordinator nhả, và test crash assert hold đã tồn tại trong tx của worker (`holdId > 0`) trước khi kill.
- [ ] **Step 3: GREEN:** chạy ⇒ PASS; chạy lặp 3 lần liên tiếp ⇒ PASS cả 3 (ghi output thật).

### S4: `HoldService::create` nhận claim + `replay` theo trạng thái hiện tại

**Files:**
- Modify: `app/Services/HoldService.php` (`create`, constructor, thêm `replay`)
- Modify: `app/Models/SeatHold.php` (thêm `findOwnedById`)
- Test: `tests/Integration/Hold/HoldIdempotencyServiceTest.php`

**Interfaces:**
- Consumes: S2 `IdempotencyService::complete`, `IdempotencyClaim`, `StaleIdempotencyLease`.
- Produces:
  - `HoldService::__construct(Database $database)` — tự tạo `IdempotencyService` từ cùng `$database` (cùng PDO ⇒ cùng commit), như các model.
  - `HoldService::create(int $sessionId, int $showtimeId, array $seatIds, ?IdempotencyClaim $claim = null): array` — `$claim` khác null phải có outcome `claimed` (khác ⇒ `LogicException`). Ngay trước mỗi `return $this->view(...)` trong closure: `$this->writesAttempted = true; $this->idempotency->complete($pdo, $claim->id, $claim->leaseToken, 'seat_hold', $holdId, CREATED ? 201 : 200)`. `StaleIdempotencyLease` đi qua `transaction()` ⇒ rollback ⇒ ném lại nguyên dạng.
  - `HoldService::replay(int $sessionId, int $holdId, int $httpStatus): array` — chỉ đọc (không khóa, không ghi, không gọi `expireDue`); shape như `create` + `outcome` = `CREATED` nếu `$httpStatus` 201, `EXISTING` nếu 200, khác ⇒ `LogicException`; `status` = **trạng thái hiệu lực**: `expired` khi DB `expired` hoặc DB `active` mà `expires_at <= DB now`; ngược lại đúng giá trị DB (`active`, `released`, `consumed`); `seatIds` = `ShowtimeSeat::seatIdsOfHold()` hiện tại (có thể `[]`). Hold không thuộc session ⇒ `HoldException::INCONSISTENT_STATE`. Không quyết định HTTP (đó là S5).
  - `SeatHold::findOwnedById(int $holdId, int $sessionId): ?array`.

- [ ] **Step 1: Viết test** (`inventorySnapshot` như S2; `keyRow` đọc thô theo id):
  - `testCreateWithClaimCompletesKeyInSameCommit`: claim → `create(..., $claim)` ⇒ `created`; key `completed`, `resource_type='seat_hold'`, `resource_id` = id hold theo `public_code`, `http_status=201`, `lease_token IS NULL`.
  - `testExistingOutcomeCompletesWith200`: tạo hold không key → claim key mới → `create` cùng tập ⇒ `existing`; key `completed`, `http_status=200`, resource = hold cũ.
  - `testStaleLeaseOwnerCannotComplete`: hai `Database`/`HoldService` trên hai PDO (A = fixture PDO, B = PDO mới cùng config). A claim → `forceLeaseExpired` → B claim (token B) → A `create(..., claimA)` ⇒ `StaleIdempotencyLease`; không có hold nào của suất, ghế vẫn `available` → B `create(..., claimB)` ⇒ `created`; DB đúng 1 hold, key `resource_id` = hold của B.
  - `testHoldErrorRollsBackAndKeepsKeyProcessing`: ghế bận → `create(..., $claim)` ⇒ `HoldException SEATS_UNAVAILABLE`; key `processing`, token cũ (service không gọi `fail`; đó là việc controller).
  - `testReplayOfLiveHoldKeepsStoredOutcomeWithoutWriting`: create có key (201) → `$before = inventorySnapshot()` + `keyRow` → `replay(session, holdId, 201)` ⇒ `outcome 'created'`, `status 'active'`, cùng `publicCode`, `expiresAt`, `hardExpiresAt`, `seatIds` = 2 ghế; snapshot + key row không đổi. Lặp với hold `existing` và `replay(..., 200)` ⇒ `outcome 'existing'`.
  - `testReplayAfterReleaseReportsReleasedWithEmptySeats`: create có key → `release(session, code)` → `$before` → `replay(..., 201)` ⇒ `status 'released'`, `seatIds === []`, `outcome 'created'`; snapshot không đổi (ghế vẫn `available`).
  - `testReplayAfterExpiryCleanupReportsExpired`: create có key → `forceExpired(code)` → `expireDueHolds($showtimeId)` (đường dọn thật của `bin/expire-holds.php`) ⇒ trả 1; DB hold `expired`, ghế `available` → `$before` → `replay` ⇒ `status 'expired'`, `seatIds === []`; snapshot không đổi (không hồi sinh, không gán lại ghế).
  - `testReplayOfUnsweptExpiredHoldReportsExpiredWithoutWriting`: create có key → `forceExpired(code)` (chưa dọn: DB vẫn `active`, ghế `held`) → `$before` → `replay` ⇒ `status 'expired'`; snapshot không đổi (replay không tự dọn).
  - `testReplayOfOtherSessionsHoldIsInconsistent`: ⇒ `HoldException::INCONSISTENT_STATE`.
- [ ] **Step 2: RED:** PHP bỏ qua tham số thừa nên `create(..., $claim)` vẫn chạy ⇒ kỳ vọng FAIL ở assertion (key vẫn `processing`; `testStaleLeaseOwnerCannotComplete` thấy 2 hold) và Error `Call to undefined method HoldService::replay()`; dán output.
- [ ] **Step 3: Implement** theo Interfaces.
- [ ] **Step 4: GREEN** + chạy lại `HoldServiceTest`, `HoldServiceRaceTest` ⇒ PASS (đường không key không đổi).

### S5: `HoldController::create` + route wiring (H04 qua HTTP)

**Files:**
- Modify: `app/Controllers/HoldController.php` (constructor nhận `IdempotencyService`; `create`)
- Modify: `app/Services/HoldException.php` (thêm `isClientError(): bool`)
- Modify: `routes/web.php:95-97` (factory truyền `new IdempotencyService($database)`)
- Test: `tests/Integration/Hold/HoldIdempotencyApiTest.php` (helper `dispatch`/`post`/`json` theo `HoldApiTest`; `post` thêm tham số `?string $idempotencyKey` ⇒ `server['HTTP_IDEMPOTENCY_KEY']`; thêm `dispatchOn(PDO $pdo, Request $r)` dựng `AppContext` trên PDO được truyền — dùng cho `FaultInjectingPdo`)
- Test: `tests/Unit/Services/HoldExceptionTest.php`

**Interfaces:**
- Consumes: S2 `claim`/`fail`/`sessionScope`/`hashPayload`/`KEY_PATTERN`/`IdempotencyException`; S4 `create(..., $claim)`, `replay`; fault seam.
- Produces:
  - `HoldController::__construct(AppContext $context, HoldService $holds, IdempotencyService $idempotency)`. Luồng `create` đúng sơ đồ "Transaction boundary". Map: `conflict` ⇒ 409 `idempotency_key_reused`; `in_progress` và `StaleIdempotencyLease` ⇒ 409 `request_in_progress`; replay ⇒ theo D5: `status` hiệu lực `active` ⇒ `http_status` đã lưu + payload như `viewPayload()`; `expired` ⇒ 410 `hold_expired`; `released`/`consumed` ⇒ 200 + payload; mọi nhánh replay thêm `Idempotent-Replayed: true`. `HoldException` với `isClientError() === true` ⇒ trả response của `holdError()` rồi gọi `fail(id, token, response status)` (lỗi của `fail` chỉ `error_log`, vẫn trả 4xx gốc); `isClientError() === false` hoặc Throwable khác ⇒ không gọi `fail`. Lỗi trong claim ⇒ 503 `service_unavailable`.
  - `HoldException::isClientError(): bool` — true đúng 7 reason `INVALID_SEATS`, `SHOWTIME_NOT_ON_SALE`, `SEATS_UNAVAILABLE`, `ACTIVE_HOLD_EXISTS`, `HOLD_NOT_FOUND`, `HOLD_EXPIRED`, `HOLD_NOT_ACTIVE` (đúng tập `holdError()` map ra 4xx); false cho `INCONSISTENT_STATE`, `CALLER_TRANSACTION`, `COMMIT_OUTCOME_UNKNOWN`, `TRANSACTION_CLOSE_FAILED`, `ROLLBACK_FAILED`.

- [ ] **Step 1: Viết test:**
  - `testSameKeyReplaysSameHold` (H04): POST key K ⇒ 201 `created`; POST lại K cùng body (seat_ids đảo thứ tự) ⇒ 201, `outcome 'created'`, cùng `code`, `hold.status 'active'`, header `Idempotent-Replayed: true`; DB 1 hold; `assertNoInternalIds`, body không chứa `lease_token`/`"id"`.
  - `testReplayOfExistingOutcomeKeeps200`: tạo hold không key → POST K cùng tập ⇒ 200 `existing` → POST K lại ⇒ 200 `existing`, header replay.
  - `testSameKeyDifferentPayloadIs409` (H04): K với ghế {0} rồi K với ghế {1} ⇒ 409 `idempotency_key_reused`; ghế 1 vẫn `available`.
  - `testReplayDoesNotExtendTtl` (H04): lần 2 ⇒ `expires_at`, `hard_expires_at` trùng lần 1; `seat_holds.expires_at` và `idempotency_keys.expires_at` không đổi.
  - `testReplayAfterReleaseIs200Released`: POST K ⇒ 201 → `POST /api/holds/release` ⇒ 200 → POST K ⇒ **200**, `outcome 'created'`, `hold.status 'released'`, `hold.seat_ids === []`, header replay; ghế vẫn `available`; không có hold mới.
  - `testReplayAfterExpiryCleanupIs410`: POST K ⇒ 201 → `forceExpired(code)` → `HoldService::expireDueHolds($showtimeId)` (dọn thật) → POST K ⇒ **410** `hold_expired`, header replay; hold vẫn `expired`, ghế `available`, không có hold mới, key vẫn `completed`.
  - `testReplayOfUnsweptExpiredHoldIs410`: POST K ⇒ 201 → `forceExpired(code)` (không dọn) → `$before = inventorySnapshot()` → POST K ⇒ 410 `hold_expired`; snapshot không đổi.
  - `testInProgressKeyIs409`: claim trực tiếp qua service với scope session của cookie + hash đúng body ⇒ POST K ⇒ 409 `request_in_progress`; không tạo hold.
  - `testDefiniteFailureReleasesKeyForRetry`: ghế bị session khác giữ ⇒ POST K ⇒ 409 `seats_unavailable`, key `failed`/409; session kia release ⇒ POST K lại ⇒ 201 `created`.
  - `testCommitOutcomeUnknownDoesNotCallFail`: `$fault = new FaultInjectingPdo(...)`; `$fault->failNextCommit('rollback_then_throw', fn (PDO $p) => <COUNT(*) idempotency_keys WHERE key_hash = sha256(K) AND status = 'completed'> === 1)` (chỉ trúng commit của business tx) → `dispatchOn($fault, POST K)` ⇒ **503** `commit_outcome_unknown`. Đọc bằng PDO fixture: key `status = 'processing'` (không phải `failed`), `http_status IS NULL`, `lease_token` = `$token0` (ghi lại), `lease_until > UTC_TIMESTAMP(6)`; không hold; ghế `available`. Retry POST K bằng PDO thường **trước hạn** ⇒ 409 `request_in_progress`; `lease_token` vẫn `$token0`; không hold. `forceLeaseExpired` → POST K ⇒ 201 `created` (takeover), key `completed`, `lease_token IS NULL`.
  - `testLostCommitAckThenRetryReplays`: như trên với `'commit_then_throw'` ⇒ 503 `commit_outcome_unknown`; key `completed`, đúng 1 hold; retry POST K ⇒ 201 replay cùng `code`, header replay.
  - `testClaimFailureIs503WithoutBusinessWrite`: `failExecute(IODKU, 1, 1213)` trên fault PDO → `dispatchOn` ⇒ 503 `service_unavailable`; `executeCount(IODKU) === 1`; không hàng key, không hold; `$fault->inTransaction() === false`.
  - `HoldExceptionTest::testOnlyDefiniteReasonsAreClientErrors` (unit, data provider 12 reason): 7 reason ⇒ `true`, 5 reason ⇒ `false`.
  - `testInvalidIdempotencyKeyIs422`: `'short'`, 129 ký tự, `'a b c d e'` ⇒ 422 `invalid_idempotency_key`; không hàng key, không hold.
  - `testNoKeyKeepsLegacyBehaviour`: không header ⇒ 201 rồi 200 `existing` như `HoldApiTest::testCreateReplaceReleaseRoundTrip`; không có hàng key của session.
  - `testSameKeyDifferentSessionIsIndependent`: session X và Y cùng key K, khác ghế ⇒ cả hai 201, hai hold khác `code`.
  - `testInvalidBodyWithKeyIs422WithoutClaim`: `seat_ids` không phải mảng + key hợp lệ ⇒ 422 `invalid_request`; không hàng key.
- [ ] **Step 2: RED:** ⇒ fail (header bị bỏ qua: lần 2 trả 200 `existing`, không có `Idempotent-Replayed`; `testCommitOutcomeUnknownDoesNotCallFail` không có hàng key nào); `HoldExceptionTest` ⇒ Error undefined method `isClientError`.
- [ ] **Step 3: Implement** controller + wiring + `isClientError`.
- [ ] **Step 4: GREEN** + `HoldApiTest` ⇒ PASS không sửa.

### S6: Đóng batch — docs + full verification + bàn giao

**Files:**
- Modify: `TASKS.md` (13.1 ⬜ → 🟡, ghi chú D1 shortcut JS), `HANDOFF.md` (snapshot phiên + bằng chứng manifest). Trạng thái ✅ và hash C1 chỉ ghi ở C2.
- Không sửa: roadmap, `docs/integration-plan.md`, JS, mọi path ngoài manifest.

- [ ] **Step 1:** chạy V1–V8 (cần duyệt), dán output thật vào HANDOFF.
- [ ] **Step 2:** cập nhật TASKS/HANDOFF.
- [ ] **Step 3:** Git postflight G2 (đạt mới bàn giao); bàn giao Codex review read-only kèm: danh sách path, output G1/G2, lệnh + exit code, phần chưa kiểm.

---

## Manifest path

| Loại | Path | C1 | C2 |
|---|---|---|---|
| Migration (mới, 2) | `database/migrations/2026_11_04_008_idempotency_lease_token.up.sql`, `database/migrations/2026_11_04_008_idempotency_lease_token.down.sql` | ✓ | |
| Production (mới, 5) | `app/Models/IdempotencyKey.php`, `app/Services/IdempotencyService.php`, `app/Services/IdempotencyClaim.php`, `app/Services/StaleIdempotencyLease.php`, `app/Services/IdempotencyException.php` | ✓ | |
| Production (sửa, 5) | `app/Services/HoldService.php`, `app/Services/HoldException.php`, `app/Models/SeatHold.php`, `app/Controllers/HoldController.php`, `routes/web.php` | ✓ | |
| Test (mới, 9) | `tests/Integration/Database/IdempotencyLeaseTokenMigrationTest.php`, `tests/Integration/Hold/IdempotencyServiceTest.php`, `tests/Integration/Hold/IdempotencyRaceTest.php`, `tests/Integration/Hold/HoldIdempotencyServiceTest.php`, `tests/Integration/Hold/HoldIdempotencyApiTest.php`, `tests/Unit/Services/HoldExceptionTest.php`, `tests/Support/idempotency_worker.php`, `tests/Support/FaultInjectingPdo.php`, `tests/Support/FaultInjectingStatement.php` | ✓ | |
| Test (sửa, 1) | `tests/Integration/Hold/HoldFixtureTrait.php` | ✓ | |
| Docs schema (sửa, 1) | `docs/database-design.md` | ✓ | |
| Plan (mới, 1) | `docs/plans/2026-11-04-f1a-idempotency-lease.md` | ✓ | |
| Docs đóng task (sửa, 2) | `TASKS.md`, `HANDOFF.md` | | ✓ |

Tổng: 22 path code/test/migration; C1 = 24 path; C2 = 2 path. 18 file legacy (allowlist A18) và `.claude/settings.local.json` **không chạm, không stage** ở cả hai commit.

## Git preflight / postflight / commit gate (r3)

G1, G2 và phần kiểm của G3 chỉ dùng lệnh Git **chỉ đọc**. Lệnh mutation duy nhất là `git add` + `git commit` trong G3, chỉ chạy khi người dùng duyệt trong lượt đó. Output lưu ở scratchpad phiên: `f1a-g1-status.txt`, `f1a-g1-legacy.sha`, `f1a-g2-status.txt`, `f1a-g2-legacy.sha`, `f1a-R1.txt`, `f1a-R2.txt`. Mọi so sánh dùng `sort` + `diff` (exit 0 = khớp). **Fail-closed:** lệch ở bất kỳ bước nào ⇒ dừng, không `reset`/`restore`/unstage/xoá, báo người dùng kèm output.

**A18 — allowlist legacy phẳng (đúng 18 file; chỉ những file này được `git hash-object`, gọi theo danh sách, không glob thư mục):**
```
AGENTS.md
docs/ai-tooling.md
.agents/skills/run-tests/SKILL.md
.claude/skills/diagnosing-bugs/SKILL.md
.claude/skills/receiving-code-review/SKILL.md
.claude/skills/repo-code-review/SKILL.md
.claude/skills/run-tests/SKILL.md
.claude/skills/tdd/SKILL.md
.claude/skills/verification-before-completion/SKILL.md
.claude/skills/writing-plans/SKILL.md
docs/plans/2026-10-18-wave1-seed.md
docs/plans/2026-10-19-wave4-payments-tickets-operations.md
docs/plans/2026-10-19-wave5-identity-auth-foundation.md
docs/plans/2026-11-04-m1-booking-pending-payment.md
docs/plans/2026-11-04-mvp-completion-roadmap.md
scripts/audit_auth_rate_limits_schema.php
scripts/create_phase2.php
scripts/repair_auth_rate_limits_schema.php
```
Trạng thái kỳ vọng: 2 file đầu ` M`, 16 file còn lại `??`.

**SL — `.claude/settings.local.json` (không bao giờ đọc, `cat`, hash hay mở):** chỉ hai lệnh có chọn path:
- `git status --porcelain=v1 --ignored -- .claude/settings.local.json` ⇒ đúng một dòng khớp `^(\?\?|!!) \.claude/settings\.local\.json$` (lúc viết r3 là `!!`). Hai ký tự đầu của dòng đó là **`SL_CODE`** (`??` hoặc `!!`).
- `git ls-files -- .claude/settings.local.json` ⇒ rỗng.
- **`SL_CODE` ghi một lần ở G1 và phải giữ nguyên** ở mọi lần kiểm SL sau đó (G2, G3 bước 1 và bước 5 của cả C1, C2). Khác giá trị G1, không còn đúng một dòng, hoặc `ls-files` không rỗng ⇒ dừng.

**q — số dòng settings trong status toàn cục:** `q = 1` nếu `SL_CODE = ??`, `q = 0` nếu `SL_CODE = !!`. Lệnh toàn cục `git status --porcelain=v1 -uall` không có `--ignored`, nên file chỉ hiện khi nó là untracked không bị ignore. Khi `q = 1`, mọi tập status kỳ vọng dưới đây **thêm đúng một dòng** `SLLINE` = `?? .claude/settings.local.json`; khi `q = 0` không thêm gì. Dòng này chỉ được so như chuỗi status, không hash, không đọc nội dung.

**S0 — status đầy đủ lúc G1** (`git status --porcelain=v1 -uall`, đúng **19+q** dòng = A18 với trạng thái trên + `?? docs/plans/2026-11-04-f1a-idempotency-lease.md` + `SLLINE` nếu `q = 1`).

**G1 — preflight (trước S1 Step 1):**
1. `git symbolic-ref --short HEAD` ⇒ branch đã duyệt `B` (mặc định `feature/f1a-idempotency`; không duyệt tạo branch thì `feature/full-project-foundation`).
2. `git rev-parse HEAD` ⇒ ghi `H0`.
3. `git diff --cached --quiet` ⇒ exit 0 (index = HEAD).
4. SL đạt ⇒ ghi `SL_CODE` và tính `q` (chạy **trước** bước 5 vì S0 phụ thuộc `q`).
5. `git status --porcelain=v1 -uall` = S0 (**19+q** dòng, `diff` exit 0).
6. `git hash-object -- <18 path A18>` ⇒ `f1a-g1-legacy.sha` (`<blob> <path>`, sort theo path).

**G2 — postflight (S6 Step 3, trước bàn giao Codex):**
1. `git symbolic-ref --short HEAD` = `B`; `git rev-parse HEAD` = `H0`; `git diff --cached --quiet` exit 0.
2. `git status --porcelain=v1 -uall` = S0 ∪ E — đúng **44+q** dòng (`SLLINE` đã nằm trong S0 khi `q = 1`), E (25 dòng):
   - ` M` ×9: `app/Services/HoldService.php`, `app/Services/HoldException.php`, `app/Models/SeatHold.php`, `app/Controllers/HoldController.php`, `routes/web.php`, `tests/Integration/Hold/HoldFixtureTrait.php`, `docs/database-design.md`, `TASKS.md`, `HANDOFF.md`
   - `??` ×16: 2 migration + 5 production mới + 9 test mới (đúng path bảng manifest).
   - Path thừa/thiếu/sai trạng thái ⇒ dừng.
3. `git hash-object -- <A18>` ⇒ `f1a-g2-legacy.sha` giống hệt `f1a-g1-legacy.sha`.
4. SL đạt với `SL_CODE` = giá trị G1.
5. `git diff --check` ⇒ exit 0; ghi `git hash-object -- <24 path C1>` ⇒ **R1** (`f1a-R1.txt`) và gửi kèm bàn giao: đây là snapshot Codex review.

**G3 — commit gate fail-closed (sau Codex APPROVED + người dùng duyệt; C1 rồi C2).** Mỗi commit `Ck` có manifest `Mk` (path + trạng thái A/M) và blob đã review `Rk`:
- `M1` = 24 path: **A** ×17 (2 migration, 5 production mới, 9 test mới, plan này), **M** ×7 (5 production sửa, `HoldFixtureTrait.php`, `docs/database-design.md`). `R1` từ G2.5.
- `M2` = 2 path **M**: `TASKS.md`, `HANDOFF.md`. `R2` = `git hash-object` của hai file **sau** khi ghi 13.1 ✅ + hash C1, được người dùng/Codex xem (blob đã review).

Thứ tự, cho từng `k`:
1. **Ghim:** `symbolic-ref` = `B`; `HEAD` = parent dự kiến `P_k` (`P_1 = H0`, `P_2 = C1`); `git diff --cached --quiet` exit 0; `git hash-object -- <Mk>` = `Rk` (file không đổi từ lúc review). SL đạt với `SL_CODE` = giá trị G1. Kiểm thêm `git status --porcelain=v1 -uall`: k=1 ⇒ đúng **44+q** dòng của G2.2; k=2 ⇒ đúng **20+q** dòng của hậu kiểm C1 (A18 + ` M TASKS.md` + ` M HANDOFF.md` + `SLLINE` nếu `q = 1`).
2. **Stage đúng path:** `git add -- <Mk>` (liệt kê từng path, không `-A`, không `.`, không glob).
3. **Kiểm staged:** `git diff --cached --name-status | sort` = `Mk` (path + A/M, đúng số dòng); `git ls-files -s -- <Mk>` ⇒ mode `100644` và blob = `Rk` từng path; `git diff --cached --check` exit 0. Lệch ⇒ dừng (index đang giữ stage — báo người dùng, không tự unstage).
4. **Commit:** `git commit -F <file message trong scratchpad>` (không `-a`, không `--amend`, không `--no-verify`).
5. **Hậu kiểm:**
   - `git rev-list --parents -n 1 HEAD` ⇒ đúng một parent = `P_k`; `symbolic-ref` = `B`.
   - `git diff-tree --no-commit-id --name-status -r HEAD | sort` = `Mk`.
   - `git ls-tree HEAD -- <Mk>` ⇒ blob = `Rk` từng path.
   - `git diff --cached --quiet` exit 0 (index = HEAD mới).
   - Preserve: `git status --porcelain=v1 -uall` = sau C1: A18 + ` M TASKS.md` + ` M HANDOFF.md` + `SLLINE` nếu `q = 1` (đúng **20+q** dòng; plan đã được track nên biến khỏi `??`); sau C2: A18 + `SLLINE` nếu `q = 1` (đúng **18+q** dòng). `git hash-object -- <A18>` = `f1a-g1-legacy.sha`. SL đạt với `SL_CODE` = giá trị G1.
   - Ghi `C1`/`C2` = `git rev-parse HEAD`.

## Verification manifest (mỗi mục cần duyệt trong lượt chạy)

Project verify: `cbcancelapiverify20261030a` (theo HANDOFF Phiên 52) — xác nhận lại bằng V1; UUID lấy từ hồ sơ HANDOFF (`ac980b57-d44b-11f1-bed6-eea7761b6d84`), không từ lần đọc hiện tại. Prefix: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app`.

| # | Lệnh (sau prefix nếu là lệnh container) | Đạt khi |
|---|---|---|
| G1 | Git preflight (mục trên, host, chỉ đọc) | 6 điều kiện G1 đạt (SL đạt ⇒ `SL_CODE`, `q`; status `-uall` = 19+q dòng S0; hash A18 ghi lại) |
| V1 | `docker compose ls`; `… ps`; `printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` | `1` / `test` / `cinema_booking_test`; stack `running` (nếu `Exited` ⇒ hỏi trước khi `start`, không recreate) |
| V2 | `php bin/migrate.php status` (trước S1) | 7 applied, cuối `2026_11_03_007_seat_holds_active_session` |
| V3 | `php bin/migrate.php up` / `down --to=2026_11_03_007_seat_holds_active_session` / `up` (S1 Step 5, 7) | exit 0; `status` 8 → 7 → 8 |
| V4 | `php -l` từng file PHP trong manifest (20 file: 10 production + 9 test + trait) | `No syntax errors detected` × 20 |
| V5 | SHA-256 host = container cho 22 path code/test/migration | khớp 22/22 |
| V6 | `vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete <file>` — **mỗi file một process**: `IdempotencyLeaseTokenMigrationTest`, `IdempotencyServiceTest`, `IdempotencyRaceTest`, `HoldIdempotencyServiceTest`, `HoldIdempotencyApiTest`, `HoldExceptionTest` + regression `HoldApiTest`, `HoldServiceTest`, `HoldServiceRaceTest`, `ExpireHoldsCliTest`, `HoldActiveSessionMigrationTest`, `Wave4Test` | mỗi file `OK (N tests, M assertions)`, exit 0, 0 skipped/warning/risky |
| V7 | `IdempotencyRaceTest` lặp 3 lần | 3/3 `OK` |
| V8 | `vendor/bin/phpunit --testsuite unit` | `OK`, exit 0 |
| G2 | Git postflight (host, chỉ đọc) | 5 điều kiện G2 đạt (status `-uall` = 44+q dòng, hash A18 không đổi, `SL_CODE` trùng G1, R1 ghi lại) |

**Không thuộc F1a / chưa kiểm sau batch:** full suite integration toàn repo (F1d làm baseline tất định), trình duyệt thật (JS không đổi), deadlock **thật** trong claim (nhánh không-retry kiểm bằng inject; S3 chấp nhận deadlock thật nếu InnoDB chọn nạn nhân nhưng không ép nó xảy ra), đo độ dài business tx thật so với lease 30 s (M8 O04), log hygiene của `error_log` (F1c).

## Rollback

- **Code (chưa commit):** người dùng tự quyết `git restore -- <9 path M>` và xoá 16 file mới theo bảng manifest (agent không tự chạy Git mutation). A18 và `settings.local.json` không bị ảnh hưởng.
- **G3 dừng giữa chừng (đã stage, chưa commit):** index giữ đúng `Mk` hoặc sai; agent không tự unstage — người dùng quyết `git restore --staged -- <Mk>` rồi chạy lại G3 từ bước 1.
- **Sau C1/C2:** `git revert` từng commit (cần duyệt); C2 revert trước C1.
- **Schema verify DB:** `php bin/migrate.php down --to=2026_11_03_007_seat_holds_active_session` (đã chứng minh ở S1 Step 7). Down chạy được cả khi còn hàng; mất `lease_token` ⇒ hàng `processing` còn lại bị takeover với `lease_token <=> NULL` sau khi up lại — chấp nhận vì chỉ dev/verify.
- **Dữ liệu test:** mọi hàng `idempotency_keys` của test thuộc session được track và bị xoá ở `deleteOwned()`; baseline so toàn row bắt rò rỉ. Hàng tạo qua `FaultInjectingPdo` dùng cùng scope session được track nên cũng bị dọn.
- **Production khi rollback code mà giữ migration:** cột NULL thừa, luồng không key không đọc cột ⇒ vô hại.

## Commit (sau Codex APPROVED + người dùng duyệt)

- **Branch:** `feature/f1a-idempotency` tạo từ `feature/full-project-foundation` tại `H0` (tạo branch là Git mutation — cần duyệt; nên tạo trước G1 để G1 ghi đúng branch).
- **C1 — code:** 24 path cột C1 ở bảng manifest. Message:
  ```
  feat(idempotency): add lease-fenced idempotency keys for POST /api/holds

  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  ```
- **C2 — docs đóng task:** `TASKS.md` (13.1 ✅ + hash C1), `HANDOFF.md` (snapshot + hash C1 + bằng chứng). Message: `docs: close Task 13.1 idempotency lease (F1a)` + dòng Co-Authored-By như trên.
- Mỗi commit đi qua đủ 5 bước G3 (ghim → stage đúng path → kiểm staged manifest/blob/check → commit → hậu kiểm parent/manifest/blob/index/preserve). Agent không tự stage/commit/push; chỉ chạy G3 khi người dùng duyệt trong lượt đó.

## Self-review

- **Spec coverage:** migration 008 + database-design trước (S1); claim/complete/fail + takeover SQL + `StaleIdempotencyLease` (S2); actor scope, header 8–128, TTL 24 h (Global + S2/S5); áp `POST /api/holds` (S5); test bắt buộc roadmap: H04 ba test (S5), `testInProgressBeforeLeaseExpiryIs409` (S2), `testCrashBeforeBusinessCommitAllowsTakeoverOnlyAfterLease` (S2 có hold + ghế thật, + biến thể process S3), `testStaleLeaseOwnerCannotComplete` (S4, 2 connection), `testCompletionRollsBackWithBusinessTx` (S2 có hold + ghế thật), `testTwoConcurrentClaimsSameKeyOneWins` (S3, barrier), migration up/down (S1 Step 7).
- **Finding r1:** 1 → D5/S4/S5; 2 → S2/S3; 3 → Fault seam + S5; 4 → Transaction helper + S2 Step 2; 5 → Git G1–G3; 6 → Manifest cột C1/C2 + mục Commit.
- **Finding r2:** 1 → D7 r3, Transaction helper r3, fault seam (`serverRollback`, `rollbackCallCount`), S2 Step 2, S3, S5; 2 → A18 + SL + S0/G1/G2 `-uall`; 3 → G3 r3.
- **Kiểm chéo không còn retry:** grep plan cho "retry" chỉ còn ở D7/helper (nói **không** retry), S3 (worker không retry), test name `…IsNotRetried`, và "client retry cùng key".
- **Điểm còn mở:** D1–D8 chờ duyệt.
