# F1d — Scheduler + suite safety (TASKS 13.4) Implementation Plan — r14

> **Cho agent thực thi:** một batch, 4 slice TDD tuần tự (S1 → S4), rồi S5 đóng batch (full suite ×2, disposable stack: destructive + scheduler acceptance, bàn giao). Bước dùng checkbox (`- [ ]`). Docker lifecycle/exec, DB query, PHPUnit và mọi Git mutation cần người dùng duyệt **trong lượt** (AGENTS.md 6.2); `down -v` của disposable stack nằm trong script được duyệt riêng. Lệnh PHP chạy trong container `app` của verify stack, kèm `-e CINEMA_VERIFY_SERVER_UUID=<uuid>` và `MSYS_NO_PATHCONV=1` khi gọi từ Git Bash. Không commit giữa các slice. C1 (code) và C2 (docs) chỉ sau Codex APPROVED + người dùng duyệt. Phương thức thực thi: **Native**.

**Goal:**
- Có service `scheduler` (image `app`, `bin/scheduler.php`, vòng 30 s, job đầu tiên `expire-holds`, healthcheck heartbeat) để hold quá hạn được thu hồi mà không cần request.
- Full suite mặc định **tất định**: 2 lần liên tiếp cùng số test/assertion, exit 0, **0 skipped**.
- Hai ca cần DB rỗng thành test thật trong group `destructive`, bị loại khỏi suite mặc định, chỉ chạy trên **disposable verify stack** (MySQL mới) tự dọn.
- Assertion count không phụ thuộc thời gian chờ (`RateLimitTest::awaitCleanupTrigger()`).
- Rà bằng chứng và đóng TASKS 7.2 (CSRF).

**Architecture:**
- `bin/scheduler.php`: vòng lặp CLI thuần PHP (image không có `pcntl`), mỗi tick chạy tuần tự job trong `config/scheduler.php` bằng subprocess có timeout + SIGKILL + reap có hạn; heartbeat JSON (`at`, `pid`, `jobs`) ghi nguyên tử (temp + `rename`); `--health` cho healthcheck. Không relay output thô của job (chỉ dòng bộ đếm).
- Test chạy process con dùng **một helper chung** `tests/Support/ProcessRunnerTrait.php` (timeout, drain stdout/stderr đồng thời, SIGKILL + reap có hạn, cleanup trong `finally`, env = `array_replace(getenv(), $overrides)`), có self-test riêng trong suite mặc định.
- Suite safety: `tests/Integration/Destructive/FreshDatabaseTest.php` (`@group destructive`), mỗi test **tự sở hữu DB**: guard + DB phải rỗng ở `setUp`, trả DB về rỗng trong `tearDown`/`finally`. `phpunit.xml` loại thư mục + group; `phpunit.destructive.xml` chạy riêng.
- "DB riêng" = **disposable verify stack** (project tên duy nhất mỗi lượt) dựng + dọn bởi một script fail-closed có `trap`. Scheduler acceptance cũng chạy trên stack này sau khi migrate — **không** chạy trên verify DB dùng chung.

**Tech Stack:** PHP 8.4.13 CLI, MySQL 8.4.11, PHPUnit 10.5.66, Docker Compose, `compose.verify.yaml`.

**Spec:**
- `docs/plans/2026-11-04-full-project-completion-roadmap.md`: "F1d — Scheduler + suite safety", Q10, R1, R12, R37, mục 3 điểm 9 và 12.
- TASKS 13.4 ("Rà và đóng 7.2 trong F1"), TASKS 7.2.
- HANDOFF Phiên 40–42: `BLOCKED — SUITE SAFETY`.

---

## Delta r14 (Codex final review R1 `7e17f3b5…2f0b`: CHANGES_REQUIRED — 1 HIGH, Standards + Spec)

| Finding | Sửa ở đâu |
|---|---|
| **HIGH** `FreshDatabaseTest::tearDown()` gọi `resetDatabase()` cả khi `setUp` đã **từ chối** DB (guard identity/opt-in đạt nhưng `tables() !== []`): PHPUnit vẫn chạy `tearDown` sau failure ở `setUp` (bằng chứng V7 r9: 4 failure record = setUp + tearDown), `resetDatabase()` chỉ guard lại env/UUID rồi DROP mọi TABLE/VIEW ⇒ **xoá chính dữ liệu mà guard DB-rỗng vừa từ chối**. Opus đọc lại source: đúng (`FreshDatabaseTest.php:31-50, 114-126`). Root cause ở **spec**: D4 ghi "`tearDown` **luôn** `resetDatabase()`". | D4, S3, V7, V9, khung Disposable 6.1b/6.3. |

**Sửa (r14, D4):** ownership tường minh. `private bool $ownsDatabase = false;` — `setUp` chỉ đặt `true` **sau khi** guard và `assertSame([], tables())` cùng đạt. `tearDown`: chưa sở hữu ⇒ chỉ `$this->pdo = null`, **không** query/DDL, không assert; đã sở hữu ⇒ giữ nguyên luồng hiện tại (guard lại ⇒ FK off ⇒ DROP ⇒ inner `finally` FK on ⇒ `assertSame([], …)`), kể cả khi test fail giữa chừng. `resetDatabase()`, guard, `finally` FK không đổi. Comment docblock lớp + D4 đổi "luôn reset" ⇒ "reset khi đã nhận ownership".

**Regression (TDD, đỏ trước):** test thứ ba `testRejectedSetUpLeavesExistingDataUntouched()` trong `FreshDatabaseTest` (cùng group/guard):
1. (đã sở hữu DB rỗng) `CREATE TABLE f1d_sentinel (id INT PRIMARY KEY)` + `INSERT (1)`.
2. `runProcess([PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.destructive.xml', '--filter', 'testSeedRefusesOnUnmigratedDatabase'], [], [], 120)` (env kế thừa opt-in/UUID; `timedOut` ⇒ fail).
3. Child: exit ≠ 0; stdout chứa `destructive: DB phải rỗng khi bắt đầu test` và `Failures: 1`; **không** chứa `destructive reset lỗi`/`object còn sót`.
4. Parent: `tables() === ['f1d_sentinel']` và `COUNT(*) = 1` (dữ liệu bị từ chối còn nguyên). `tearDown` của parent (đã sở hữu) dọn.
Trước sửa: child `tearDown` DROP `f1d_sentinel` ⇒ bước 4 fail (RED). Sau sửa ⇒ GREEN. Filter chỉ nhắm test seed ⇒ không đệ quy.

**Hệ quả số liệu:** destructive = **3** test (V9 `OK (3 tests, …)`); không opt-in (V7) ⇒ **3** failure record (chỉ setUp, `tearDown` không còn guard lại) thay cho 4. Suite mặc định không đổi (thư mục/group bị loại) ⇒ V8 giữ nguyên `24629` (kiểm bằng `--list-tests`, không chạy lại full suite). Manifest không thêm path (C1 vẫn 19; blob `FreshDatabaseTest` + plan đổi ⇒ R1 mới).

**Thực thi r14 (mỗi bước runtime duyệt riêng trong lượt):**
1. Sol pha R: chỉ thêm test thứ ba (chưa sửa ownership). Script `f1d-disposable-r5.sh` = r4 + (a) 6.1b thêm: SHA-256 host của `FreshDatabaseTest.php` = env `F1D_FRESH_SHA` (thiếu/lệch ⇒ exit 1 preflight) và host = container, `php -l` trong container `app` disposable; (b) 6.3 kỳ vọng `OK (3 tests, …)`; (c) header r5. Self-check tĩnh + Opus review.
2. **RED** (runtime #4): r5 một lần ⇒ kỳ vọng exit **83** tại 6.3, destructive.log có đúng 1 failure ở `testRejectedSetUpLeavesExistingDataUntouched` (bước 4), 2 test cũ pass, cleanup PASS. Khác ⇒ dừng.
3. Sol pha G: sửa ownership (D4 r14) + docblock. Opus review diff.
4. **GREEN** (runtime #5): r5 một lần (`F1D_FRESH_SHA` mới) ⇒ toàn bộ 6.1–6.7 PASS, `OK (3 tests, …)` ⇒ V9 r14.
5. Runtime #6 (stack dùng chung, chỉ đọc/guard-red, không DDL): V3 `php -l` + V4 hash host = container cho `FreshDatabaseTest.php`; S3 Step 3 `--list-tests` (mặc định 0 / destructive **3**); S3 Step 4 guard đỏ ⇒ `Tests: 3`, `Failures: 3`, mỗi test 1 lần, 3 message `CINEMA_DESTRUCTIVE_DB_OK`, inventory TABLE/VIEW trước/sau trùng `bd4c5fcd…d425`, 8/8 applied.
6. Sol: cập nhật TASKS 273 + HANDOFF Phiên 57 (r14). G2 script mới (`f1d-g2-r2.sh`, hash plan/TASKS/HANDOFF mới) ⇒ R1/R2 mới ⇒ Codex re-review.

**Kết quả RED r14 (runtime #4, 14/11/2026):** pha R của Sol: `FreshDatabaseTest.php` `05c7e43a897d27327a4d7adabffec26cffbfb27d897fd15290c63e1d6e310269` (245 dòng; nền `def59bf4…8ac9`, chỉ thêm method), `f1d-disposable-r5.sh` `bcf5d4d6e3e1733bedfe194cbae800a71a97f0a476f9fb173c28907120e48241`. Chạy một lần, project `cbf1dd202611141128219494`, uuid `825547d2-e01e-11f1-868d-a2f033bad0b5`: preflight (`git_lines=39`), 6.1, 6.1b (007 + FreshDatabaseTest host = container, `php -l` OK), 6.2 PASS; 6.3 `..F`, `Tests: 3, Assertions: 38, Failures: 1.`, failure duy nhất `testRejectedSetUpLeavesExistingDataUntouched` — `dữ liệu bị setUp từ chối phải còn nguyên`, expected `['f1d_sentinel']`, actual `[]` (`FreshDatabaseTest.php:104`; các assertion child trước đó đạt) ⇒ **tái hiện đúng finding**; `SCRIPT_EXIT=83`; `CLEANUP PASS containers=0 networks=0 volumes=0 shared=unchanged git=unchanged`. Artifact: destructive.log `a6fe2e6d…a4b2`, wrapper stdout `5698fb01…540a`, stderr `c8cb5a0b…a19`.

**Kết quả GREEN r14 (runtime #5, 14/11/2026) ⇒ V9 r14 đạt:** pha G của Sol: `FreshDatabaseTest.php` `fd3a62096c9a4a3ab1d2847135cde956e054dba1ae895ebf755a6ddb4d9435cb` (255 dòng, 10551 B, LF; đúng 4 chỗ D4 r14). `f1d-disposable-r5.sh` (`bcf5d4d6…8241`) một lần, project `cbf1dd2026111415192098f9`, uuid `c7865dc0-e03e-11f1-9055-0acc49607817`, `SCRIPT_EXIT=0`: preflight (`git_lines=39`), 6.1, 6.1b (007 + FreshDatabaseTest host = container, `php -l` OK), 6.2, 6.3 `OK (3 tests, 39 assertions)`, 6.4 hai chu kỳ F0 `7ed05db4…8343` / F1 `39f9cb48…473b`, 6.5 healthy, 6.6 heartbeat `15:21:02Z`→`15:21:32Z` (30 s) cùng `pid=1` + `job=expire-holds exit=0`, 6.7 `headers=1 main=1 job=0 health=0 bad=0` ×3 + stop; `CLEANUP PASS containers=0 networks=0 volumes=0 shared=unchanged git=unchanged`; `F1D DISPOSABLE PASS`. Artifact: wrapper stdout `31cd492e…8ead`, stderr `33ff5a69…2207`, destructive.log `206ece97…2f60`, top-1 `b6308cb5…fd7e`, postcheck `6e7c628f…04c6`. V9 r13 (r4, 2 test) được thay bằng lần này.

**Kết quả bước 5 r14 (runtime #6, 15/11/2026) ⇒ V3/V4 (FreshDatabaseTest) + V7 r14 đạt:** `f1d-s3-step4c.sh` (`0b97e898221d32bc2204a57425db3fb514b358c4c5eb8cb61644b1bbc1e24564`, nền `f1d-s3-step4b.sh` `9c95972d…9e5c`) một lần trên verify stack dùng chung, exit 0: precheck (`app running`, `db healthy`, identity `1/test/cinema_booking_test`, không opt-in); V4 host = container `fd3a6209…35cb`; V3 `php -l` OK; list mặc định destructive = 0; list destructive đúng 3 tên; guard đỏ `Tests: 3, Assertions: 3, Failures: 3.` — mỗi test 1 failure `destructive guard: CINEMA_DESTRUCTIVE_DB_OK phải = 1 …` (chỉ setUp); migrate 8/8; inventory trước = sau 30 dòng `bd4c5fcd…d425` (cmp byte-for-byte). Artifact: wrapper stdout `9dc65201…3a39`, destructive.log `963dca21…27bb`, list-default `8a272b5e…95ff9`, list-destructive `5ab36226…75dd`.

**Trạng thái r14:** Codex final CHANGES_REQUIRED (1 HIGH) ⇒ đã sửa; RED (#4) + GREEN/V9 r14 (#5) + V3/V4/V7 r14 (#6) đạt; V8 giữ (suite mặc định không chứa destructive, xác nhận list = 0). Còn: bước 6 (TASKS/HANDOFF r14, G2 r2) ⇒ Codex re-review; F1 chưa hoàn tất.

**Codex re-review (15/11/2026, R1 `c59395889d5af3ddeedea444a279d87778d7ac7212104d2f709625a5cd2a98c2`, R2 `0cfcb296…fb26`, 21/21 blob khớp):** Standards APPROVED (0 mới; HIGH cũ CLOSED); Spec CHANGES_REQUIRED **1 LOW**: S3 Interfaces/Step 1/Step 3–4 và S5 Step 4 + khung 6.3 còn contract cũ (tearDown vô điều kiện, 2 test/4 failure, step4b, `OK (2 tests,`). **Sửa (chỉ plan, không code/test/runtime):** đồng bộ các mục đó với D4 r14 ownership, 3 test, guard đỏ 3/3 qua `f1d-s3-step4c.sh`, `OK (3 tests,`; giá trị r9–r13 giữ dạng lịch sử ghi rõ đã bị thay. Mention cũ trong Delta r13/r12/r9 là lịch sử, giữ nguyên. Còn: TASKS/HANDOFF ghim plan mới ⇒ G2 r3 ⇒ Codex re-review lần 2.

## Delta r13 (S5 Step 4 r3 FAIL tại 6.7 — parser `docker compose top`)

| Finding | Sửa ở đâu |
|---|---|
| S5b Step 4a–4b (pha A, writer Sol): `007 down` sửa theo D13, SHA-256 `b5a85b796d5af728a4e29828d3433af702faf46c3a65b2e4cff6e8ad24bd0fa3` (25 dòng, 1512 B, LF); `007 up` không đổi `85e9e5f6…1de2`. Opus review lại trên host: đếm grep cấu trúc đạt (2 ALTER, 1 DROP FK, 1 ADD CONSTRAINT, 0 `FOREIGN_KEY_CHECKS`/`IF EXISTS`/`ALGORITHM=`, 1 `shortcut:`), FK khớp `003 up:72-73`. **S5b Step 4c thay bằng bước 6.1b** của script disposable (hash host = container trong `app` của disposable stack, không exec vào stack dùng chung). | S5b, khung Disposable (6.1b). |
| S5 Step 4 lần r3 (`f1d-disposable-r3.sh`, 20879 B, SHA-256 `3c55b7c89665f3966f17a4839332258b08f4803c6becaaa960507ebb43ede08f`, project `cbf1dd202611131255344d8d`, uuid `87fe5979-df61-11f1-85d2-6a5afd98d7e8`) `SCRIPT_EXIT=88`. **Đạt (runtime):** preflight (`git_lines=37`), 6.1, 6.1b, 6.2, 6.3 `OK (2 tests, 28 assertions)` (1553 hết), 6.4 hai chu kỳ `F0=F0b=F0c` (`7ed05db455b655909debfdcfbb653f2df183789a7297d05101a4a776ee658343`), `F1=F1b=F1c` (`39f9cb48e0b44cabafba7fd9d0267b0470d3cac39db216e15fec37680dfa473b`), 6.5 healthy, 6.6 heartbeat `12:57:07Z`→`12:57:37Z` (30 s), cùng `pid=1`, log `job=expire-holds exit=0`. **FAIL** 6.7 mẫu 1: `headers=0 main=0 job=0 health=0 bad=0`. Trap: `CLEANUP PASS containers=0 networks=0 volumes=0 shared=unchanged git=unchanged`. | S5 Step 4, V9. |
| Root cause (đọc artifact `…-top-1.txt`): Compose đang dùng in **bảng gộp** `SERVICE  #  UID  PID  PPID  C  STIME  TTY  TIME  CMD`, không phải khối per-container bắt đầu bằng `UID PID …`; regex header của `TOP_AWK` neo `^UID` ⇒ không nhận header ⇒ không đếm dòng nào. Dữ liệu mẫu thật hợp lệ: đúng 1 dòng CMD `php bin/scheduler.php`. Lỗi **expectation định dạng của harness** (kế thừa r2, chưa từng chạy tới 6.7), không phải lỗi scheduler. | Khung Disposable bước 6.7 (r13). |

**Sửa (r13):** chỉ regex header của `TOP_AWK`: chấp nhận tiền tố tuỳ chọn `SERVICE[[:space:]]+#[[:space:]]+` trước `UID…CMD`; `pos = index($0, "CMD")`, cách cắt cột CMD, allowlist chính xác (đúng 1 main, ≤ 1 job, ≤ 1 health, 0 khác), `headers=1`, 3 mẫu cách 2 s, `stop` + `Running=false` giữ nguyên. Với định dạng gộp, dòng dữ liệu phải có cột SERVICE = `scheduler` (khác ⇒ `bad`). Self-check tĩnh (không Docker) trước khi duyệt: chạy awk trên `…-top-1.txt` thật ⇒ `headers=1 main=1 job=0 health=0 bad=0`; mẫu định dạng cũ (`UID PID …`) ⇒ cùng kết quả; mẫu có CMD lạ ⇒ `bad=1`; mẫu không header ⇒ `headers=0`.

**Script mới** `f1d-disposable-r4.sh` (scratchpad phiên Opus `63bdeb2e-a8a9-4594-b12d-1e72cabd6751`, chạy từ phiên đó theo contract r7) = r3 + chỉ đổi `TOP_AWK` (+ header comment r4, mã exit không đổi). Capture `f1d-disposable-r4-wrapper.stdout`/`.stderr`. Chạy lại **toàn bộ** 6.1–6.7 trên disposable stack mới (mỗi lần chạy là một stack mới; không chạy riêng 6.7). r1/r2/r3 và mọi artifact giữ nguyên; không retry r3.

**Artifact r3 (giữ nguyên):** `f1d-disposable-r3-wrapper.stdout` `e96d5876ec69e9b1a954daabfeb8936a3acd8d102f131e9c9065f562bc688703`; `…-r3-wrapper.stderr` `0eee201c061aa4272d7c284c6bce7800d813411c2e5b2f9c32ae5ae5355ada94`; `…-cbf1dd202611131255344d8d-destructive.log` `c9124f5acdb7c08b8e734923496808e9291b100bb7f73eaebffaec38ac1ca1aa`; `…-top-1.txt` `790435908f402ccf4f5367b22e3c892a73a394fd7422af8b42696b2429c85551`; `…-diag.log` `d3050a8864e3b92f3bf1200d415000749cd197bedaaceda172881222ef673532`; `…-postcheck.txt` `6e7c628f…04c6`.

**Trạng thái r13:** V8 đạt (S5 Step 2c: hai lượt `OK (1769 tests, 24629 assertions)`, JUnit 0 testcase lệch); S5 Step 3 PASS; S5b 4a–4b PASS (static), 4c thay bằng 6.1b PASS (runtime r3); destructive + chu kỳ 007 + scheduler healthy/heartbeat **đã có bằng chứng runtime r3** nhưng V9 cần cả 6.7 trong **cùng một lần chạy** ⇒ S5 Step 4 **chưa đạt**; Step 5 chưa bắt đầu.

Không đổi: Spec, manifest (18 code/config/test/migration, C1 19), D1–D13, `FreshDatabaseTest`, acceptance V9, G1/G2/G3, rollback, số test.

## Delta r12 (S5 Step 4 FAIL tại destructive — migration 007 down lỗi 1553)

| Finding | Sửa ở đâu |
|---|---|
| S5 Step 4 lần r2 (`f1d-disposable-r2.sh`, 15062 B, SHA-256 `8b40951f7061ca829dbb15b6355b1c71d06ba0f49dd618299e766fdccfabc0f5`, project `cbf1dd20261113084510f270`, uuid disposable `8c080d26-df3e-11f1-844d-b6e6b098b971`) **FAIL exit 83** (`F1D DISPOSABLE FAIL(83): destructive exit=1`). Preflight PASS, 6.1 PASS, 6.2 PASS. Destructive: `Tests: 2, Assertions: 21, Failures: 1.` — `testSeedRefusesOnUnmigratedDatabase` đạt; `testMigrateUpDownUpCycleOnFreshDatabase` fail ở `down` (exit 9): `[down] rolled back 2026_11_04_008_idempotency_lease_token` rồi `DOWN failed for 2026_11_03_007_seat_holds_active_session … ERROR 1553 (HY000) at line 12: Cannot drop index 'uq_seat_holds_showtime_active_session': needed in a foreign key constraint`. Trap: `CLEANUP PASS containers=0 networks=0 volumes=0 shared=unchanged git=unchanged`. Scheduler acceptance (6.4–6.7) **chưa chạy**. | Delta r12, Global Constraints, D13, Manifest (+1 path), S5b mới, S5 Step 4, khung Disposable bước 6.4, G2/G3, V4/V9, Rủi ro, Chưa kiểm, Rollback, Commit, Self-review r12. |
| Root cause (SOURCE_INSPECTION; chờ Codex xác nhận): `003` tạo `seat_holds` với `CONSTRAINT fk_seat_holds_showtime FOREIGN KEY (showtime_id)` nhưng **không** có index nào bắt đầu bằng `showtime_id` (`uq_seat_holds_id_showtime` là `(id, showtime_id)`) ⇒ MySQL tự tạo index ngầm `fk_seat_holds_showtime (showtime_id)`. `007 up` thêm `uq_seat_holds_showtime_active_session (showtime_id, active_session_id)` ⇒ MySQL **lặng lẽ bỏ** index ngầm vì UQ mới phục vụ được FK. `007 down` drop UQ mà không có index thay thế ⇒ 1553. `004`–`008` không thêm index `showtime_id`-đầu nào trên `seat_holds` (grep). Lỗi ở **down file**, không ở migrator/test. | Sửa duy nhất `database/migrations/2026_11_03_007_seat_holds_active_session.down.sql` (D13). |
| Checksum (SOURCE_INSPECTION): checksum chỉ lấy từ **up**: `bin/migrate.php:255` `checksumOfFile()` = `hash_file('sha256')`; `:474` `applyOne(…, checksumOfFile($upPath), …)`; `:410` `status` so `checksumOfFile($m['up'])`; `rollbackOne()` (`:577`–`:592`) chạy down rồi `DELETE FROM schema_migrations`, không đọc/ghi checksum. ⇒ sửa down **không** làm `status` của DB đã apply báo `MISMATCH`. Up 007 phải giữ nguyên byte: SHA-256 `85e9e5f637a4bf946284acc228c0c0e10ceb6e84643957c624cfb6bc4bd11de2`; down hiện tại (bằng chứng FAIL): `5920a5a0f300e2486f949cac6d9342609ba5f2edbf310684ae43cb757af0fd54`. | S5b Step 4a/4b. |

**Artifact lần r2 — giữ nguyên, không sửa/ghi đè/xoá** (scratchpad phiên `a4c55fbe-78bb-4ed3-9288-3743c8c789a2`; bytes, SHA-256):

| Artifact | B | SHA-256 |
|---|---|---|
| `f1d-disposable-r2.sh` | 15062 | `8b40951f7061ca829dbb15b6355b1c71d06ba0f49dd618299e766fdccfabc0f5` |
| `f1d-disposable-r2-wrapper.stdout` | 860 | `f6f80142f59a2e3d48cd29a5fe524ff69552807373bcdd75a550e5a7d36273d0` |
| `f1d-disposable-r2-wrapper.stderr` | 1090 | `74d4dd3f5f697e003cd9f31e7bafefa7f78d0d45a3f76d7989b92bc3c2a59b78` |
| `f1d-disposable-cbf1dd20261113084510f270-destructive.log` | 1005 | `165d76194432c0a42374fcdff4e880ea50fe150f0544bdcba6dde2034267dc11` |
| `…-diag.log` | 7218 | `4ee1cd0cb8cb2e67aec83e3f74b3e1f4d1e1695c5f114c920d01c4bda6274b19` |
| `…-down.log` | 624 | `8645ef63511f74ad103d0fa626093226f17daffc2f9878eed6f7c573b1296975` |
| `…-git-before.txt` = `…-git-after.txt` | 1408 | `f8bbbcbc9d5ff4424bd2569fc049d51f34954a6967214226080d0b6e1cbd38b1` |
| `…-shared-before.txt` = `…-shared-after.txt` | 209 | `bd320ddbce07fb3fc2590d44bf9dbe031a7af95078dd067b7e32e19cf8acd3ea` |
| `…-postcheck.txt` | 44 | `6e7c628f337d5decb45b83b8bb4f7cc6a568923638644d66075f0de0018004c6` |
| `…-resources.txt` | 137 | `cb7012770a29e3f060e9f63141212166b73c76a60f466e10c164b4336cb0cf50` |
| `…-uuid.txt` | 37 | `e62ce2509566cb81d309ba69e87714f8dea6f3d04e19dd14e8852be01ec9f72d` |

Artifact lần r1 (`f1d-disposable.sh`, project `cbf1dd202611130240332ac5`, Delta r11) cũng giữ nguyên. Lần chạy kế tiếp dùng script **mới** `f1d-disposable-r3.sh` + `f1d-disposable-r3-wrapper.stdout`/`.stderr`; không retry r2.

**Trạng thái r12:** V8 **đạt** (S5 Step 2c PASS); S5 Step 3 PASS; S5 Step 4 **chưa đạt** (r1 FAIL Git preflight, r2 FAIL exit 83 destructive); S5 Step 5 **chưa bắt đầu**.

Không đổi: Spec, `FreshDatabaseTest` (không thêm assertion), acceptance destructive (`OK (2 tests,`) và scheduler (6.5–6.7), ownership/trap/cleanup, số test 1769 mặc định + 2 destructive, G1 19, sau C1 20, sau C2 18, prefix r8/r11. FK `fk_seat_holds_showtime` giữ nguyên tên/cột/đích/`RESTRICT`.

## Delta r11 (S5 Step 4 FAIL tại Git preflight — đường dẫn `git -C`)

| Finding | Sửa ở đâu |
|---|---|
| S5 Step 4 (`f1d-disposable.sh`, SHA-256 `1b1834a4ac100628aab546d783c23f3c12c75882b6f7cbff4e28b30f0327bba4`, project `cbf1dd202611130240332ac5`) exit 1 ở preflight: `fatal: cannot change to '/c/Users/KhangNguyen/Downloads/cinema_booking': No such file or directory` ⇒ `preflight: git status lỗi`. Root cause (Codex xác nhận): với `MSYS_NO_PATHCONV=1`, git.exe nhận nguyên path Git Bash `/c/…` (cùng loại lỗi docker.exe ở r8). Script dừng **trước** trap và `owned=1` ⇒ không lifecycle, không resource project được tạo; chỉ chạy inventory label (rỗng), `image inspect` ×2, đọc identity stack dùng chung. Artifact lần fail giữ nguyên: `f1d-disposable-cbf1dd202611130240332ac5-shared-before.txt` (209 B, `43d2636e…a1a`), `…-git-before.txt` (0 B), `f1d-disposable-wrapper.stdout` (253 B, `bee5b605…c1e`), `f1d-disposable-wrapper.stderr` (99 B, `c0733bd8…beb`). | **r11 supersede quy tắc đường dẫn Git của r4/r8:** khi `MSYS_NO_PATHCONV=1`, mọi `git -C` dùng `REPO_DIR_WIN` (`C:/…`); `REPO_DIR` (`/c/…`) chỉ còn cho thao tác bash (`[ -f ]`/`[ -r ]` `.env`, `is_within`, filesystem) và boundary. Helper disposable: `git_status() { GIT_OPTIONAL_LOCKS=0 git -C "$REPO_DIR_WIN" status --porcelain=v1 -uall; }` (`GIT_OPTIONAL_LOCKS=0` như G1: không refresh index). Đồng bộ: prefix S0 (comment), S5 Step 4, khung Disposable stack script (Git, bước 2, `on_exit`), Rủi ro. Step 4 chạy lại bằng script **mới** `f1d-disposable-r2.sh`, capture `f1d-disposable-r2-wrapper.stdout`/`.stderr`; `f1d-disposable.sh` và mọi artifact lần fail giữ nguyên, không ghi đè. **Step 4 chưa đạt** cho tới khi r2 PASS. |

Không đổi: Spec, manifest (17 code/config/test, C1 18), acceptance S5 Step 4/V9, ownership, lifecycle, trap, phạm vi cleanup, số test 1769, G1/G2/G3, rollback. Delta/Self-review lịch sử (r4, r8) giữ nguyên văn; quy tắc `git -C "$REPO_DIR"` trong đó đã bị r11 thay thế.

## Delta r10 (S5 Step 2 FAIL — nguồn lệch assertion thứ hai: `LogLeakTest`)

| Finding | Sửa ở đâu |
|---|---|
| S5 Step 2 (`f1d-s5-step2.sh`, SHA-256 `c81cc5ad…e80f`) **FAIL**: hai lượt exit 0, cùng 1769 test, assertions `24681` vs `24680` (lệch −1). Chẩn đoán JUnit r3 (`f1d-s5-diag-junit.sh`, SHA-256 `b8d45a9f…3c8a`; artifact `f1d-diag-diff.tsv` SHA-256 `8c45ad32…b23e`): hai lượt `24680` vs `24679`, đúng **1** testcase lệch `App\Tests\Integration\Security\LogLeakTest::testQueryStringSentinelsNotInAccessLog` 25 → 24, tổng delta per-test = delta summary. Root cause (SOURCE_INSPECTION, Codex xác nhận): `newLogBytes()` gọi `assertIsResource($handle)` mỗi lần đọc log, và được gọi **trong vòng poll** của `waitForMarkedLine()` / `waitForErrorLine()` (kể cả qua `errorLogBarrier()` ← `assertSentinelAbsentFromLogs()`) ⇒ tổng assertion phụ thuộc số lần poll. Mọi test của `LogLeakTest` đi qua ít nhất một vòng poll ⇒ đều có thể lệch, r3 chỉ quan sát một. | Manifest thêm `tests/Integration/Security/LogLeakTest.php` (M, slice S5a). S5 Step 2a–2c mới (sửa + bằng chứng trước/sau + acceptance lại). V3/V4/V5/V8, G2, G3, Commit, Rollback cập nhật số. **S5 Step 2 vẫn FAIL** cho tới khi Step 2c PASS; r3 chỉ là chẩn đoán. S5 Step 3 chưa bắt đầu. |

Ghi chú: SOURCE_INSPECTION trước r3 kết luận `waitForMarkedLine` có số assertion cố định vì chỉ xét assertion **trực tiếp** trong hàm; bỏ sót assertion **gián tiếp** trong `newLogBytes()`. r10 sửa đúng chỗ dùng chung (`newLogBytes`), không sửa caller.

Không đổi: Spec, acceptance goal (full suite ×2 cùng N/M, 0 skipped), `FreshDatabaseTest`, S1–S4, số test (1769 mặc định, 2 destructive), G1 19, sau C1 20, sau C2 18, quy tắc cấm `compose config`, prefix r8.

## Delta r9 (runtime correction S3 Step 4 — Codex xác nhận root cause)

| Finding | Sửa ở đâu |
|---|---|
| Lần chạy S3 Step 4 (`f1d-s3-step4.sh`, SHA-256 `a1128f86…beed`) fail-closed: PHPUnit exit 1, `There were 4 failures:`, `Tests: 2, Assertions: 4, Failures: 4.`; cả 4 đều `destructive guard: CINEMA_DESTRUCTIVE_DB_OK`. Root cause: **expectation sai** — PHPUnit 10.5.66 ghi **riêng** failure của `setUp` (guard) và của `tearDown` (guard chạy lại trong `resetDatabase()`) ⇒ 2 test × 2 guard path = **4 failure records**. Guard và `FreshDatabaseTest` đúng; giữ nguyên code. | S3 Step 4 + V7: kỳ vọng sửa thành 4 failure records (chi tiết tại S3 Step 4). Post-failure audit chỉ đọc (`f1d-s3-step4-audit.sh`, SHA-256 `68576469…254c`) PASS: inventory TABLE/VIEW 30 dòng, SHA-256 `bd4c5fcd678e4babef738ca49612c5e89b9039be0b65ff790cb7fbea250ed425` trước = sau (byte-for-byte), migration 8/8 applied. Step 4 chạy lại bằng script mới `f1d-s3-step4b.sh` (artifact `f1d-s3s4b-*`), không ghi đè artifact cũ; **Step 4 chưa đạt** cho tới khi Step 4b PASS. |

Không đổi: Spec, manifest (17 path C1), `FreshDatabaseTest`, S1/S2/S4/S5, số test (+9 mặc định, 2 destructive), acceptance goal, G1/G2/G3, rollback.

## Delta r8 (sửa theo failure Nhóm C — Codex xác nhận root cause)

| Finding | Sửa ở đâu |
|---|---|
| Nhóm C (`f1d-s0-recon.sh`, r7) exit 1: `couldn't find env file: C:\c\Users\KhangNguyen\Downloads\cinema_booking\.env`. Root cause: `MSYS_NO_PATHCONV=1` giữ path Git Bash `/c/…` khi truyền cho docker.exe. Không phải lỗi `.env`/container/DB; fail-closed trước khi chạm container. | (1) Hai dạng path: `REPO_DIR` (`pwd -P`, `/c/…`) và `REPO_DIR_WIN="$(cd "$REPO_DIR" && pwd -W)"` (`C:/…`). (2) `pwd -W` lỗi, `REPO_DIR_WIN` rỗng, chứa `..` hoặc không khớp `^[A-Za-z]:/` ⇒ exit 79 trước mọi lệnh Docker. (3) `REPO_DIR_WIN` **chỉ** cho path option của docker.exe: S0 `DC` (⇒ `P`, S0–S5) và disposable `COMPOSE_BASE` (⇒ `DCP`/`DCPS`/`DCS`). (4) `REPO_DIR` `/c/…` giữ cho `[ -f ]`/`[ -r ]` `.env`, `git -C`, `is_within`, thao tác filesystem bash, artifact. (5) Giữ `MSYS_NO_PATHCONV=1` cho path trong container. Rủi ro + Self-review r8 cập nhật. |

Không đổi: Spec, manifest (17 path C1), số test (+9 mặc định, 2 destructive), G1 19 / G2 37 / sau C1 20 / sau C2 18, rollback, contract scratchpad r7.

## Delta r7 (sửa theo Codex review bước chuẩn bị S0 — 2 blocker)

| Finding | Sửa ở đâu |
|---|---|
| 1. Prefix Compose của S0 (và mọi lệnh `P` ở S1–S5) chỉ có `-f`, chưa ghim `.env` khi gọi từ scratchpad | S0: định nghĩa `REPO_DIR` + `DC` = `docker compose --project-directory "$REPO_DIR" --env-file "$REPO_DIR/.env" -f "$REPO_DIR/compose.verify.yaml" -p cbcancelapiverify20261030a`; `P = DC exec -T -e CINEMA_VERIFY_SERVER_UUID=… app`. Mọi `docker compose … ps` / `P …` ở S0–S5 dùng `DC`/`P` này. Quy tắc cấm `docker compose … config` giữ nguyên. |
| 2. Disposable script ghim `SCRATCHPAD_DIR` của phiên lịch sử `b4ec24ca…` | Mục "Disposable stack script": `SCRATCHPAD_DIR` thành **template** — writer điền đúng absolute path scratchpad của **phiên thực thi** khi tạo script; không tự dò, không fallback, không dùng scratchpad phiên cũ; canonicalize `pwd -P`; `SCRIPT_DIR` phải **bằng đúng** `SCRATCHPAD_DIR`; vẫn kiểm ngoài `REPO_DIR`; hash + người dùng duyệt **sau khi** đã điền path; phiên thực thi khác ⇒ tạo lại + duyệt lại. Rủi ro + Self-review r7 cập nhật. |
| 3. (cùng nguyên tắc 2) G1 đọc baseline A18/status từ scratchpad phiên cũ | G1: baseline A18 và status **nhúng nguyên văn** trong script G1 của phiên thực thi; script kiểm SHA-256 đầy đủ của nội dung nhúng = `b997f27b52095224dac9a1939a890a970ec4edfed5a384aa15b21edc534fc30b` / `dca6fbebcb1d6d13bf62bf66fb556f1c123ef7a04fdcabb36c451d4573f39b76`; không đọc file ở scratchpad phiên khác. |
| 4. S3 seed trên DB chưa migrate | `testSeedRefusesOnUnmigratedDatabase` gọi `[PHP_BINARY, 'bin/seed.php', 'seed']` (subcommand hợp lệ, giống mặc định `runSeedCli()` của `SeedCliGuardTest`); cấm gọi thiếu subcommand (exit 2 `Usage`, không chứng minh guard schema). |

Không đổi: Spec, manifest (17 path C1), số test (+9 mặc định, 2 destructive), G1 19 / G2 37 / sau C1 20 / sau C2 18, rollback.

## Delta r6 (sửa theo Codex re-review r5 — Spec APPROVED; Standards 1 MEDIUM)

| Finding | Sửa ở đâu |
|---|---|
| S4 Step 7 chạy `docker compose … config --services` — mâu thuẫn quy tắc cấm `compose config` (r5) và không dùng prefix đã ghim | **Chọn phương án kiểm source tĩnh:** S4 Step 7 viết lại thành đọc `compose.verify.yaml`/`compose.yaml` bằng Read/grep trên host (khóa service, `profiles`, image, command, healthcheck, env, network, không `container_name`/`ports`), không chạy Docker. Quy tắc cấm `docker compose … config` giữ nguyên, áp cho **toàn plan**. Phân giải profile thật được chứng minh ở S5 Step 4. Cập nhật "Chưa kiểm" và Self-review r6. |

## Delta r5 (sửa theo Codex re-review r4 — 2 MEDIUM)

| Finding | Sửa ở đâu |
|---|---|
| 1. Compose env | Mọi prefix Compose (`DCP`, `DCPS`, `DCS`, kể cả trong `on_exit`) thêm `--project-directory "$REPO_DIR" --env-file "$REPO_DIR/.env"`. Preflight chỉ kiểm `[ -f "$REPO_DIR/.env" ] && [ -r "$REPO_DIR/.env" ]` — không `cat`/`grep`/hash/log nội dung; script **cấm** `docker compose … config` (in ra secret đã nội suy). |
| 2. Scheduler profile | Thêm `DCPS=("${DCP[@]}" --profile scheduler)`. **Mọi** thao tác liên quan scheduler (`up`, `ps`/poll, `exec` heartbeat, `logs`, `top`, `stop`) và **mọi** `down`/diagnostics trong trap dùng `DCPS`. `DCP` chỉ dùng cho `db`/`app`/destructive/migrate. |
| 3–4. Đồng bộ + rà | Delta r5, mục Disposable stack script, S5 Step 4, Rủi ro, Self-review r5; rà lại: không còn lệnh scheduler dùng `DCP`, không còn prefix Compose thiếu `--project-directory`/`--env-file`. |

## Delta r4 (sửa theo Codex re-review r3 — Spec APPROVED; Standards 1 MEDIUM)

| Finding | Sửa ở đâu |
|---|---|
| MEDIUM: boundary/đường dẫn của disposable script | Mục "Disposable stack script" — khung r4: (1) chuẩn hoá `REPO_DIR`, `SCRIPT_DIR`, `SCRATCHPAD_DIR` đều bằng `pwd -P` (dạng `/c/…` của Git Bash); (2) kiểm boundary theo **path component** bằng `is_within()` (`[ "$a" = "$b" ]` hoặc `case "$a" in "$b"/*)`), không so prefix giữa `/c/…` và `C:/…`; (3) **chọn một cách**: mọi lệnh dùng đường dẫn tuyệt đối — `git -C "$REPO_DIR" …` và `docker compose -f "$REPO_DIR/compose.verify.yaml" -p "$P" …`; script không `cd` vào repo; (4) mọi lệnh compose (`up`, `ps`, `logs`, `top`, `stop`, `down`, `exec`) dùng đúng tiền tố `DCP=(docker compose -f "$REPO_DIR/compose.verify.yaml" -p "$P")`, thêm `--profile scheduler` cho `up scheduler`/`down`; lệnh đọc stack dùng chung dùng `DCS=(docker compose -f "$REPO_DIR/compose.verify.yaml" -p cbcancelapiverify20261030a)`; (5) artifact chỉ dưới `SCRIPT_DIR`; snapshot/G2 status bằng `git -C "$REPO_DIR" status --porcelain=v1 -uall`. |

## Delta r3 (sửa theo Codex re-review r2 — Spec APPROVED; Standards CHANGES_REQUIRED, 4 finding)

| Finding | Sửa ở đâu |
|---|---|
| 1. Disposable script chưa fail-closed đủ | Mục "Disposable stack script" viết lại: `set -Eeuo pipefail`; mọi lệnh inventory Docker qua `inv()` kiểm exit code (lỗi ⇒ abort, không coi rỗng là thành công); preflight chạy **trước** khi cài trap; `trap on_exit EXIT` chỉ cài sau khi mọi absence check đạt; `owned=0` ⇒ `1` ngay trước lệnh lifecycle đầu tiên; `on_exit` **không** chạy `down -v` khi `owned=0`; giữ primary exit code + quy tắc exit 70. |
| 2. `resetDatabase()` có thể để FK tắt | D4 + S3 Interfaces: `SET FOREIGN_KEY_CHECKS=0` ⇒ `try` DROP ⇒ inner `finally` luôn `SET FOREIGN_KEY_CHECKS=1`; lỗi DROP là lỗi gốc (lỗi bật lại FK chỉ đính kèm); sau đó liệt kê và assert không còn object (BASE TABLE, VIEW). |
| 3. Kiểm process scheduler chưa tất định | S5 Step 4 + script bước 6.7: lấy mẫu `docker compose top scheduler` **3 lần cách 2 s**, so CMD với allowlist chính xác: đúng 1 `php bin/scheduler.php`; ≤ 1 `/usr/local/bin/php /var/www/html/bin/expire-holds.php`; ≤ 1 `php bin/scheduler.php --health --max-age=90`; CMD khác ⇒ fail. |
| 4. Artifact của script | Script tính `SCRIPT_DIR` tuyệt đối (`cd "$(dirname "$0")" && pwd -P`), assert nằm trong scratchpad và **không** nằm trong repo; mọi log/diagnostics ghi `"$SCRIPT_DIR/f1d-disposable-$P-*.log"`; script so `git status -uall` trước/sau; G2 kiểm không có path ngoài A18 + manifest + TASKS/HANDOFF. |

## Delta r2 (sửa theo Codex review r1 — CHANGES_REQUIRED, Standards 4 + Spec 4)

| Finding | Sửa ở đâu |
|---|---|
| 1. Scheduler acceptance trên verify DB dùng chung | D8 viết lại: acceptance chạy trên **disposable stack** sau `migrate up` (S5 Step 4, script `f1d-disposable.sh`). Verify stack dùng chung không bao giờ chạy service `scheduler`. `SchedulerCliTest` (fixture + cleanup `HoldFixtureTrait`) vẫn chứng minh expire hold thật bằng `--once`. |
| 2. Disposable stack chưa fail-closed | D1 + mục "Disposable stack script": project tên duy nhất `cbf1dd<UTC yyyymmddHHMMSS><4 hex>`; preflight không có container/network/volume mang label project; ghi danh sách resource tạo ra; `trap … EXIT` luôn thu diagnostics + `down -v --remove-orphans` đúng project, giữ primary exit code; postcheck 0 resource. Duyệt riêng. |
| 3. Destructive tests phụ thuộc thứ tự | D4 viết lại: mỗi test `setUp` yêu cầu DB rỗng, `tearDown` luôn `resetDatabase()` (drop mọi bảng dưới guard) rồi assert rỗng; không dựa vào thứ tự khai báo. |
| 4. `runCli` thiếu timeout/drain/reap | `ProcessRunnerTrait::runProcess()` (S1) + `ProcessRunnerTraitTest` (child treo ⇒ timeout, `/proc/<pid>` biến mất, không rò; stdout+stderr lớn đồng thời không deadlock). `FreshDatabaseTest`, `SchedulerLoopTest`, `SchedulerCliTest` đều dùng trait. |
| 5. Assertion count không tất định | Thêm `tests/Integration/Auth/RateLimitTest.php` (M) — slice S2: bỏ `assertInstanceOf` trong vòng poll, parse lỗi ⇒ `fail()` ngay (fail-closed), đúng **một** assertion khi tới mốc. Proof: chạy test 3 lần trước/sau sửa, ghi assertion count (S2 Step 1/4). Manifest, V3/V4/V5, G2/G3, rollback cập nhật. |
| 6. Acceptance scheduler chưa chứng minh vòng lặp | S5 Step 4: ≥ 2 heartbeat cách nhau 25–45 s, cùng container ID/StartedAt và cùng `pid` trong heartbeat; healthy; sau `stop` container `Running=false`, không process scheduler/job nào còn chạy trong project. |
| 7. Env helper | `ProcessRunnerTrait`: `assertIsArray(getenv())` rồi `array_replace(getenv(), $overrides)`, bỏ khóa trong `$remove`; `testEnvOverrideReplacesInheritedValue` (putenv biến cha, override ở child, child in giá trị ⇒ bằng override; biến không override vẫn kế thừa). |
| 8. Rà lại toàn bộ | D1–D12, manifest (17 path), số test, verification, rủi ro, rollback, self-review viết lại. |

---

## Global Constraints

- Scheduler: "image `app`, `bin/scheduler.php`, vòng 30 s, job đầu tiên `expire-holds`; healthcheck heartbeat file". **Không** thêm `worker`/`mailpit` (M5a).
- Suite safety: hai test "sang group `destructive` chạy trên DB riêng; full suite mặc định loại group đó".
- Acceptance: "full suite mặc định 2 lần cùng số test/assertion, exit 0; `docker compose ps` thấy `scheduler` healthy".
- Không đổi schema đích; không sửa file **up** của migration nào (checksum) và không thêm migration mới — ngoại lệ duy nhất (r12, D13): sửa `007 down` để rollback chạy được; không sửa guard migrate/seed; **không** chạy `migrate down` trên verify DB dùng chung hay dev DB (chỉ disposable stack); không lifecycle/`down -v` trên verify stack dùng chung `cbcancelapiverify20261030a`; không chạm stack dev; không build lại image.
- Log không chứa token/PII nguyên vẹn (F1c).
- Comment tiếng Việt, tên tiếng Anh, PSR-12, `declare(strict_types=1)`.

## Quyết định (chờ duyệt cùng plan)

| # | Quyết định | Lý do / phương án khác |
|---|---|---|
| D1 (r2) | "DB riêng" = **disposable verify stack**, project tên duy nhất mỗi lượt `cbf1dd<UTC yyyymmddHHMMSS><4 hex>`, dựng/dọn bởi `f1d-disposable.sh` (mục riêng bên dưới). | Guard seed chỉ nhận đúng tên `cinema_booking_test` (`bin/seed.php:83`); database phụ cần sửa guard production. |
| D2 | Hai test cũ chuyển sang `FreshDatabaseTest` (`@group destructive`), **xoá** hai method skip khỏi `Wave1Test`/`SeedCliGuardTest`. | Tách class rõ metadata. |
| D3 | Loại khỏi suite mặc định hai lớp: `<exclude>tests/Integration/Destructive</exclude>` + `<groups><exclude><group>destructive</group></exclude></groups>` trong `phpunit.xml`; `phpunit.destructive.xml` chạy riêng thư mục đó. Kiểm bằng `--list-tests`. | Không phụ thuộc ưu tiên `--group` vs XML. |
| D4 (r2) | `FreshDatabaseTest` mỗi test **độc lập**: `setUp` guard (fail, không skip) `CINEMA_VERIFY_STACK=1`, `CINEMA_DESTRUCTIVE_DB_OK=1`, `DATABASE()=cinema_booking_test`, `@@server_uuid = CINEMA_VERIFY_SERVER_UUID`, rồi `tables() === []` ⇒ **chỉ khi cả hai đạt** mới `ownsDatabase = true` (r14); `tearDown` `resetDatabase()` **chỉ khi đã sở hữu** (kể cả test fail giữa chừng; chưa sở hữu ⇒ không query/DDL) (r3, r14): guard lại ⇒ `SET FOREIGN_KEY_CHECKS=0` ⇒ `try` DROP VIEW/TABLE theo `SHOW FULL TABLES` ⇒ inner `finally` luôn `SET FOREIGN_KEY_CHECKS=1`; lỗi DROP là lỗi gốc, lỗi bật lại FK đính kèm; sau đó liệt kê object còn sót và `assertSame([], …)`. | Failure giữa chừng không để test sau chạy trên DB bẩn. |
| D5 | Scheduler subprocess runner: `--once`, `--health [--max-age=N]` (mặc định 90), `--config=<path>`, `--heartbeat=<path>` (mặc định env `CINEMA_SCHEDULER_HEARTBEAT`, rồi `/tmp/cinema-scheduler.heartbeat`). Exit: 0 ổn; 1 job lỗi/timeout (`--once`) hoặc heartbeat cũ/thiếu (`--health`); 2 sai tham số/config. | Không `pcntl`; vòng lặp dừng bằng SIGTERM của `docker stop`. |
| D6 | `config/scheduler.php` = `['interval_seconds' => 30, 'job_timeout_seconds' => 25, 'jobs' => ['expire-holds' => ['bin/expire-holds.php']]]`. | Một nơi đăng ký job cho M1/M2d. |
| D7 | Log job: `[scheduler] job=<name> exit=<code\|timeout> ms=<n>` + dòng stdout của job **chỉ khi** khớp `^[a-z_]+=\d+( [a-z_]+=\d+)*$`; stderr của job bị bỏ. Heartbeat: `{"at":"<UTC ISO8601>","pid":<getmypid()>,"jobs":{…}}`. | Log hygiene F1c; `pid` để chứng minh cùng process qua nhiều tick. |
| D8 (r2) | Service `scheduler` ở `compose.verify.yaml` nằm dưới `profiles: ["scheduler"]` và **chỉ** được bật trong disposable stack (S5 Step 4). Verify stack dùng chung không bật. `compose.yaml` (dev) có `scheduler` chạy mặc định. | Tránh đua với `ExpireHoldsCliTest` (assert đúng `expired_holds=2`) và không thu hồi dữ liệu hold của verify DB dùng chung. |
| D9 | Giữ `Wave1Test::testBinMigrateUpIsIdempotentOnAlreadyAppliedVersion` trong suite mặc định. | Verify DB đã đủ 8 version ⇒ `up` no-op (S0 xác nhận). |
| D10 (r2) | Baseline full suite **2 lần** trước khi sửa (S0) để đo skip và độ lệch assertion count thật. Fail/skip/warning ngoài 2 skip đã biết, hoặc lệch count ở test khác ngoài `RateLimitTest::testCleanupFailureAfterCommitDoesNotBecome503` ⇒ dừng, báo, không mở rộng phạm vi khi chưa duyệt. | Không đoán nguồn không tất định. |
| D11 | 7.2 CSRF đóng ở C2 bằng bằng chứng: `CsrfServiceTest` (10), `CsrfServiceIntegrationTest` (3) và guard CSRF có trong 2 lần full suite S5. Không đổi code CSRF. | Theo TASKS 13.4. |
| D12 (r2) | `RateLimitTest::awaitCleanupTrigger()`: vòng poll **không** gọi assertion; `createFromFormat` trả `false` ⇒ `fail('UTC_TIMESTAMP(6) không parse được: …')` ngay; khi tới mốc ⇒ đúng một `assertInstanceOf(DateTimeImmutable::class, $now)` rồi `return`; hết hạn 12 s ⇒ `fail` như cũ. | Trước đây mỗi vòng poll cộng 1 assertion ⇒ tổng assertion phụ thuộc thời gian chờ. |
| D13 (r12) | `007 down` = **hai câu**: (1) `ALTER TABLE seat_holds DROP FOREIGN KEY fk_seat_holds_showtime;` (2) **một** `ALTER TABLE seat_holds DROP INDEX uq_seat_holds_showtime_active_session, DROP COLUMN active_session_id, ADD CONSTRAINT fk_seat_holds_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id) ON DELETE RESTRICT ON UPDATE RESTRICT;` — FK y hệt `003`. Không có `index_name` ⇒ MySQL tạo lại index **ngầm** tên `fk_seat_holds_showtime (showtime_id)` như sau `003`/`006`; `007 up` lần sau lại tự bỏ index ngầm ⇒ chu kỳ up/down lặp vô hạn, schema sau up/down/up trùng schema fresh. `FOREIGN_KEY_CHECKS` giữ mặc định 1 (migrator/`sql_client` không đổi) ⇒ câu (2) kiểm toàn bộ dữ liệu khi thêm FK; vi phạm ⇒ lỗi rõ (1452), không âm thầm. Up 007 **không** đổi byte. | **A — loại:** một câu `ADD INDEX <tên> (showtime_id), DROP INDEX uq…, DROP COLUMN …` giữ FK liên tục nhưng index mới là **tường minh** ⇒ `up` lần sau **không** tự bỏ nó: schema up/down/up có index thừa so với fresh và `down` lần 2 lỗi 1061 `Duplicate key name`. **B — loại:** một câu `DROP FOREIGN KEY` + `ADD CONSTRAINT` cùng tên cần `ALGORITHM=INPLACE` ⇒ phải `SET FOREIGN_KEY_CHECKS=0` (trái quy ước "KHÔNG tắt FK" của down 003; thêm FK không kiểm dữ liệu) và việc trùng tên trong một câu chưa được chứng minh trên 8.4. **Giới hạn D13:** giữa câu (1) và (2) bảng không có FK showtime (DDL implicit commit); (2) lỗi ⇒ client dừng, `schema_migrations` vẫn giữ 007, FK vắng — cùng loại giới hạn đã biết của 003/007 (Task 3.1.5); down chỉ chạy trên disposable/test, guard đã chặn dev. Ghi dòng `shortcut:` trong file. |

## Review Focus

1. **Scheduler đua với dữ liệu dùng chung:** D8; S5 Step 2 kiểm `ps` của verify stack dùng chung không có `scheduler` trước mỗi lần suite.
2. **Child process treo/rò:** `ProcessRunnerTrait` timeout + SIGKILL + reap có hạn + `finally`; `ProcessRunnerTraitTest`; scheduler timeout job riêng (`testHungJobIsKilledAfterTimeout`).
3. **Destructive chạy trên DB có dữ liệu hoặc để lại DB bẩn:** guard D4 trong `setUp` và `resetDatabase()`; S1 Step 4 chứng minh guard trên stack dùng chung (đỏ, DB không đổi).
4. **Disposable stack không được dọn khi lỗi:** `trap` + postcheck label; script giữ primary exit code.
5. **Assertion count dao động:** D12 + baseline ×2 (S0) + suite ×2 (S5).

---

## Manifest

| Path | Loại | Slice |
|---|---|---|
| `tests/Support/ProcessRunnerTrait.php` | A (test support) | S1 |
| `tests/Support/scheduler_fake_job.php` | A (test support) | S1 |
| `tests/Unit/Support/ProcessRunnerTraitTest.php` | A (test) | S1 |
| `tests/Integration/Auth/RateLimitTest.php` | M (test) | S2 |
| `tests/Integration/Destructive/FreshDatabaseTest.php` | A (test) | S3 |
| `phpunit.destructive.xml` | A (config) | S3 |
| `phpunit.xml` | M (config) | S3 |
| `tests/Integration/Database/Wave1Test.php` | M (test) | S3 |
| `tests/Integration/Seed/SeedCliGuardTest.php` | M (test) | S3 |
| `bin/scheduler.php` | A (prod) | S4 |
| `config/scheduler.php` | A (prod) | S4 |
| `tests/Unit/Bin/SchedulerLoopTest.php` | A (test) | S4 |
| `tests/Integration/Hold/SchedulerCliTest.php` | A (test) | S4 |
| `bin/expire-holds.php` | M (prod, chỉ comment `shortcut`) | S4 |
| `compose.yaml` | M (config) | S4 |
| `compose.verify.yaml` | M (config) | S4 |
| `tests/Integration/Security/LogLeakTest.php` | M (test, chỉ `newLogBytes()`; r10) | S5a |
| `database/migrations/2026_11_03_007_seat_holds_active_session.down.sql` | M (migration down, D13; r12) | S5b |
| `docs/plans/2026-11-06-f1d-suite-safety.md` | A (plan) | — |

**Tổng (r12):**
- **18** path code/config/test/migration; PHP **13** (không đổi); config không PHP **4**; SQL **1** (`007 down`; `007 up` **không** thuộc manifest, phải giữ SHA-256 `85e9e5f6…1de2`).
- C1 = **19** path: A ×10 (không đổi), M ×9 (8 của r10 + `007 down`).
- C2 = 2 path (không đổi). Script `f1d-disposable-r3.sh` ở scratchpad, ngoài manifest. A18 và `.claude/settings.local.json` **không chạm, không stage**.

**Tổng (r10, lịch sử — r12 thay thế số liệu):**
- **17** path code/config/test; PHP **13** (A: `ProcessRunnerTrait`, `scheduler_fake_job.php`, `ProcessRunnerTraitTest`, `FreshDatabaseTest`, `bin/scheduler.php`, `config/scheduler.php`, `SchedulerLoopTest`, `SchedulerCliTest`; M: `RateLimitTest`, `Wave1Test`, `SeedCliGuardTest`, `bin/expire-holds.php`, `LogLeakTest`); config không PHP **4** (`phpunit.xml`, `phpunit.destructive.xml`, `compose.yaml`, `compose.verify.yaml`).
- C1 = **18** path: A ×10 (2 prod + 6 test/support + 1 config + plan), M ×8 (`RateLimitTest`, `phpunit.xml`, `Wave1Test`, `SeedCliGuardTest`, `bin/expire-holds.php`, `compose.yaml`, `compose.verify.yaml`, `LogLeakTest`).
- C2 = 2 path (`TASKS.md` 13.4 ✅ + 7.2 ✅, `HANDOFF.md`).
- Script vận hành `f1d-disposable.sh` nằm ở **scratchpad**, không thuộc repo/manifest.
- A18 và `.claude/settings.local.json` **không chạm, không stage**.

Phát sinh path ngoài manifest ⇒ dừng, báo, xin cập nhật manifest trước khi sửa.

---

## S0 — Recon + baseline (cần duyệt Docker exec + full suite trong lượt)

Prefix (r8; dùng cho S0–S5, gọi từ Git Bash với `MSYS_NO_PATHCONV=1`, không phụ thuộc thư mục hiện hành):
```bash
REPO_DIR="$(cd /c/Users/KhangNguyen/Downloads/cinema_booking && pwd -P)"   # dạng /c/… — bash, [ -f ]/[ -r ], boundary, artifact (r11: KHÔNG dùng cho git -C)
REPO_DIR_WIN="$(cd "$REPO_DIR" && pwd -W)" || { echo "path: pwd -W lỗi"; exit 79; }   # dạng C:/… — path option của docker.exe và `git -C` (r11)
case "$REPO_DIR_WIN" in ''|*'..'*) echo "path: REPO_DIR_WIN rỗng/có .."; exit 79 ;; esac
[[ "$REPO_DIR_WIN" =~ ^[A-Za-z]:/ ]] || { echo "path: REPO_DIR_WIN không phải Windows absolute"; exit 79; }
DC=(docker compose --project-directory "$REPO_DIR_WIN" --env-file "$REPO_DIR_WIN/.env" -f "$REPO_DIR_WIN/compose.verify.yaml" -p cbcancelapiverify20261030a)
P=("${DC[@]}" exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app)
```
Trong plan, `docker compose … ps` của stack dùng chung = `"${DC[@]}" ps`; `P <lệnh>` = `"${P[@]}" <lệnh>`. Script S0 chỉ kiểm `.env` bằng `[ -f "$REPO_DIR/.env" ] && [ -r "$REPO_DIR/.env" ]` (dạng `/c/…`), không đọc nội dung. `MSYS_NO_PATHCONV=1` giữ nguyên để path **trong container** (`/tmp/…`, `/var/www/html/…`) không bị Git Bash chuyển; vì thế mọi path **host** đưa vào docker.exe phải là `REPO_DIR_WIN` (r8 — `/c/…` bị docker.exe hiểu thành `C:\c\…`). r11: cùng lý do, mọi `git -C` chạy dưới `MSYS_NO_PATHCONV=1` dùng `REPO_DIR_WIN` (git.exe không tìm thấy `/c/…`).

- [ ] **Step 1 (chỉ đọc source):** `bin/migrate.php` `runDown()` (≈486–534): `down` không `--to` rollback mọi version, hành vi `schema_migrations` sau down; `bin/seed.php` thứ tự guard (env ⇒ forbidden ⇒ `DATABASE()` ⇒ schema) để chắc DB rỗng tên `cinema_booking_test` cho stderr chứa `migrate`; quyền `cinema_app` trên `cinema_booking_test` có `DROP` (grant từ `MYSQL_DATABASE`).
- [ ] **Step 2:** `docker compose … ps` (`app` running, `db` healthy, không `scheduler`); `P printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` = `1/test/cinema_booking_test`; `P php bin/migrate.php status` ⇒ 8 applied, 0 pending.
- [ ] **Step 3:** `P vendor/bin/phpunit --list-tests | grep -c -E 'testDownAndUpCycleRequiresEmptyDatabase|testRefusesWhenSchemaNotMigratedYet'` ⇒ `2`.
- [ ] **Step 4 — baseline full suite ×2 (duyệt riêng):** `P vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete` hai lần liên tiếp ⇒ `f1d-baseline-1.log`, `f1d-baseline-2.log`.
  Expected: cả hai exit 0, đúng **2 skipped** là hai test trên. Assertion count giữa hai lần có thể lệch (ghi lại). Fail/warning/skip khác ⇒ dừng (D10).

---

### S1: ProcessRunnerTrait (helper chạy process con dùng chung)

**Files:**
- Create: `tests/Support/ProcessRunnerTrait.php`, `tests/Support/scheduler_fake_job.php`
- Test: `tests/Unit/Support/ProcessRunnerTraitTest.php`

**Interfaces:**
- `trait App\Tests\Support\ProcessRunnerTrait` (dùng trong `TestCase`):
  - `protected function runProcess(array $command, array $envOverrides = [], array $envRemove = [], int $timeoutSec = 30, ?string $cwd = null): array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}`.
  - Hợp đồng (giống `runFront` F1c đã review):
    1. `$env = getenv()`; `assertIsArray($env)`; `$env = array_replace($env, $envOverrides)`; bỏ khóa trong `$envRemove`.
    2. `$proc = null`, `$procClosed = false`; `proc_open($command, [pipe r, pipe w, pipe w], $pipes, $cwd ?? <repo root>, $env)`; `assertIsResource`; `pid` từ `proc_get_status`.
    3. Đóng stdin; stdout/stderr non-blocking; vòng `stream_select` 50 ms đọc **cả hai** pipe tới EOF + process thoát, hoặc quá `$timeoutSec`.
    4. Quá hạn ⇒ `timedOut = true`, `proc_terminate($proc, 9)`, reap có hạn 5 s (`proc_get_status` + tiếp tục drain).
    5. `finally` ⇒ đóng mọi pipe; nếu chưa đóng và process còn chạy ⇒ SIGKILL + reap có hạn; `proc_close` đúng một lần chỉ khi đã thoát; lỗi cleanup ⇒ `RuntimeException` kèm lỗi gốc làm `previous`.
    6. Không tự `fail` khi timeout/exit ≠ 0 — trả kết quả để test quyết; `exit` = mã thoát lần đầu thấy `running === false` (null nếu không reap được).
- `tests/Support/scheduler_fake_job.php <mode> [arg]`: `ok` exit 0; `fail` exit 3; `sleep <pidFile>` ghi pid rồi `sleep(30)`; `print` in `token=f1dSECRET leak` + `expired_holds=3 showtimes=1`; `env <NAME>` in `getenv(NAME)`; `flood` ghi 1 MiB ra stdout và 1 MiB ra stderr xen kẽ rồi exit 0.

- [ ] **Step 1: Viết `ProcessRunnerTraitTest` (đỏ).**
  ```php
  testCapturesExitAndOutput()                    // [PHP_BINARY, fake, 'fail'] ⇒ exit 3, timedOut false
  testDrainsLargeStdoutAndStderrWithoutDeadlock() // 'flood' ⇒ exit 0; strlen(stdout) === 1048576; strlen(stderr) === 1048576; elapsed < 10
  testTimeoutKillsAndReapsHungChild()            // 'sleep <pidFile>', timeoutSec 1 ⇒ timedOut true; elapsed < 1 + 5 + 2; !file_exists("/proc/<pid>")
  testEnvOverrideReplacesInheritedValue()        // putenv('F1D_PARENT=parent'); putenv('F1D_KEEP=keep') (khôi phục trong finally)
                                                 // 'env F1D_PARENT' với override ['F1D_PARENT' => 'child'] ⇒ stdout 'child'
                                                 // 'env F1D_KEEP' không override ⇒ 'keep'; 'env F1D_PARENT' với envRemove ⇒ '' 
  ```
- [ ] **Step 2: Chạy đỏ** — `P vendor/bin/phpunit tests/Unit/Support/ProcessRunnerTraitTest.php`. Expected: lỗi `Trait "App\Tests\Support\ProcessRunnerTrait" not found`.
- [ ] **Step 3:** viết `ProcessRunnerTrait`, `scheduler_fake_job.php`.
- [ ] **Step 4: Chạy xanh** — `OK (4 tests, …)`, 0 skipped; chạy 2 lần cùng số assertion.

---

### S2: Assertion count tất định — `RateLimitTest`

**Files:**
- Modify: `tests/Integration/Auth/RateLimitTest.php` (chỉ `awaitCleanupTrigger()`, D12)

- [ ] **Step 1: Proof trước sửa** — `P vendor/bin/phpunit --filter testCleanupFailureAfterCommitDoesNotBecome503 tests/Integration/Auth/RateLimitTest.php` **3 lần**; ghi dòng `OK (1 test, N assertions)` từng lần.
  Kỳ vọng: N có thể khác nhau giữa các lần (phụ thuộc số vòng poll). Ghi nguyên văn; nếu 3 lần trùng nhau thì ghi "không quan sát được lệch trong 3 lần", không coi là bằng chứng ngược.
- [ ] **Step 2: Sửa `awaitCleanupTrigger()`** theo D12 (không đổi điều kiện mốc, deadline 12 s, `usleep(100_000)`).
- [ ] **Step 3: Mutation proof fail-closed** (không ghi file): đọc lại code xác nhận nhánh parse lỗi gọi `fail()` trước mọi `return`; không thêm seam.
- [ ] **Step 4: Proof sau sửa** — cùng lệnh 3 lần ⇒ cả 3 `OK (1 test, N assertions)` với **N giống hệt**; rồi chạy cả file `RateLimitTest` ⇒ `OK`.

---

### S3: Suite safety — group `destructive`

**Files:**
- Create: `tests/Integration/Destructive/FreshDatabaseTest.php`, `phpunit.destructive.xml`
- Modify: `phpunit.xml`, `tests/Integration/Database/Wave1Test.php` (xoá `testDownAndUpCycleRequiresEmptyDatabase` + docblock), `tests/Integration/Seed/SeedCliGuardTest.php` (xoá `testRefusesWhenSchemaNotMigratedYet`)

**Interfaces:**
- Consumes: `ProcessRunnerTrait::runProcess` (S1).
- `FreshDatabaseTest` (`App\Tests\Integration\Destructive`, `@group destructive`, `use ProcessRunnerTrait`):
  - `setUp()`: `assertDestructiveGuard()` (D4) rồi `assertSame([], $this->tables(), 'destructive: DB phải rỗng khi bắt đầu test')`, rồi mới `$this->ownsDatabase = true` (r14).
  - `tearDown()` (r14, D4 ownership): `ownsDatabase === false` (setUp từ chối: guard, DB không rỗng, lỗi PDO) ⇒ chỉ `$this->pdo = null`, return — **không** query/DDL. `ownsDatabase === true` ⇒ `resetDatabase()`; lỗi ⇒ `fail` kèm lỗi gốc; sau đó `assertSame([], $this->tables(), 'object còn sót: …')`. (r3–r13 gọi `resetDatabase()` vô điều kiện — đã thay, xem Delta r14.)
  - `resetDatabase()` (r3):
    ```php
    $this->assertDestructiveGuard();                 // guard lại trước mọi DDL
    $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $primary = null;
    try {
        foreach ($this->objects('VIEW') as $v)       { $this->pdo->exec("DROP VIEW `{$v}`"); }
        foreach ($this->objects('BASE TABLE') as $t) { $this->pdo->exec("DROP TABLE `{$t}`"); }
    } catch (\Throwable $e) {
        $primary = $e;
        throw $e;
    } finally {
        try {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (\Throwable $fk) {
            throw new \RuntimeException(
                'reset: không bật lại FOREIGN_KEY_CHECKS' . ($primary !== null ? '; lỗi gốc: ' . $primary->getMessage() : ''),
                0,
                $primary ?? $fk
            );
        }
    }
    ```
    Tên object lấy từ `SHOW FULL TABLES` (phải khớp `^[A-Za-z0-9_]+$`, khác ⇒ fail trước DROP). Lỗi bật lại FK khi đã có lỗi gốc ⇒ exception mới giữ lỗi gốc làm `previous`.
  - `private function assertDestructiveGuard(): void`, `private function resetDatabase(): void`, `private function tables(): list<string>` (`SHOW FULL TABLES`, sort, cả BASE TABLE và VIEW).
  - Lệnh CLI: `runProcess([PHP_BINARY, 'bin/seed.php', 'seed'] | [PHP_BINARY, 'bin/migrate.php', 'up'|'down'], [...override], [], 120)`; `timedOut === true` ⇒ `fail` kèm stdout/stderr. Seed **luôn** có subcommand hợp lệ `seed` (r7) — thiếu subcommand ⇒ exit 2 `Usage`, không chứng minh guard schema.
- `phpunit.destructive.xml`: `bootstrap="vendor/autoload.php"`, `failOnWarning`/`failOnRisky` như `phpunit.xml`, testsuite `destructive` = `tests/Integration/Destructive`.

- [ ] **Step 1: Viết `FreshDatabaseTest`.**
  ```php
  testSeedRefusesOnUnmigratedDatabase()
      // runProcess([PHP_BINARY, 'bin/seed.php', 'seed'], ['CINEMA_APP_ENV' => 'dev']) ⇒ !timedOut; exit !== 0; stderr chứa 'migrate'; tables() vẫn []
  testMigrateUpDownUpCycleOnFreshDatabase()
      // up (CINEMA_APP_ENV=test) ⇒ exit 0; $after1 = tables(); chứa 'schema_migrations','cinemas','seat_holds','idempotency_keys','audit_logs'; COUNT schema_migrations === 8
      // down ⇒ exit 0; array_diff(tables(), ['schema_migrations']) === []; nếu còn schema_migrations thì COUNT === 0
      // up lại ⇒ exit 0; tables() === $after1; COUNT schema_migrations === 8
      // (tearDown trả DB về rỗng — test không cần biết thứ tự chạy)
  testRejectedSetUpLeavesExistingDataUntouched()   // r14, regression D4 ownership
      // tạo bảng f1d_sentinel + 1 dòng; PHPUnit con `-c phpunit.destructive.xml --colors=never --filter testSeedRefusesOnUnmigratedDatabase`
      // ⇒ exit !== 0; stdout có 'destructive: DB phải rỗng khi bắt đầu test' + 'Failures: 1'; không 'destructive reset lỗi'/'object còn sót'
      // ⇒ tables() === ['f1d_sentinel'], COUNT === 1 (tearDown của test cha — đã sở hữu — dọn sentinel)
  ```
- [ ] **Step 2: Config + dọn test cũ** theo D2/D3.
- [ ] **Step 3: Loại trừ (chỉ liệt kê):** `P vendor/bin/phpunit --list-tests | grep -c -E 'FreshDatabaseTest|testDownAndUpCycleRequiresEmptyDatabase|testRefusesWhenSchemaNotMigratedYet'` ⇒ `0`; `P vendor/bin/phpunit -c phpunit.destructive.xml --list-tests` ⇒ đúng **3** test `FreshDatabaseTest` (r14; r9–r13: 2).
- [ ] **Step 4: Guard đỏ có chủ đích trên stack dùng chung.** **Tiêu chí hiện hành (r14, thay đoạn r9 bên dưới):** chạy bằng `f1d-s3-step4c.sh`; PHPUnit exit 1; đúng 3 test; đúng một banner `FAILURES!`; section duy nhất `There were 3 failures:`; `Tests: 3, Assertions: 3, Failures: 3.`; mỗi test `FreshDatabaseTest` đúng **1** failure (chỉ setUp — tearDown chưa sở hữu DB nên không guard lại); đúng 3 message `destructive guard: CINEMA_DESTRUCTIVE_DB_OK`; migrate 8/8; inventory trước = sau như dưới. Kết quả: Delta r14 bước 5 (runtime #6). **Lịch sử r9 (đã bị thay, không dùng làm expectation):** `P vendor/bin/phpunit -c phpunit.destructive.xml` (KHÔNG `CINEMA_DESTRUCTIVE_DB_OK`) ⇒ PHPUnit exit 1; đúng 2 test; đúng một banner `FAILURES!`; section duy nhất `There were 4 failures:`; `Tests: 2, Assertions: N, Failures: 4.`; mỗi test `FreshDatabaseTest` xuất hiện đúng 2 lần (setUp + tearDown); đúng 4 message `destructive guard: CINEMA_DESTRUCTIVE_DB_OK`; không error/warning/skipped/incomplete/risky. Guard fail ở bước kiểm env, trước khi mở PDO và trước mọi DDL (`tearDown` không reset vì guard chạy lại trong `resetDatabase()` và fail trước `DROP`). `P php bin/migrate.php status` vẫn 8/8 applied; inventory TABLE/VIEW (`P php -r` `SHOW FULL TABLES`) trước/sau trùng byte-for-byte, kỳ vọng 30 dòng, SHA-256 `bd4c5fcd678e4babef738ca49612c5e89b9039be0b65ff790cb7fbea250ed425` (đã chứng minh không đổi bởi post-failure audit r9). Chạy bằng `f1d-s3-step4b.sh`.
  GREEN thật chạy ở S5 Step 4 trên disposable stack.

---

### S4: Scheduler — runner, thu hồi hold thật, compose

**Files:**
- Create: `bin/scheduler.php`, `config/scheduler.php`
- Test: `tests/Unit/Bin/SchedulerLoopTest.php`, `tests/Integration/Hold/SchedulerCliTest.php`
- Modify: `bin/expire-holds.php` (thay dòng `shortcut: chưa gắn cron/scheduler…` bằng ghi chú đã gắn `bin/scheduler.php`), `compose.yaml`, `compose.verify.yaml`

**Interfaces:**
- `config/scheduler.php` (D6); `bin/scheduler.php` (D5/D7):
  - Validate config: `interval_seconds` 1..3600, `job_timeout_seconds` 1..`interval_seconds`, tên job `^[a-z0-9-]{1,40}$`, path tương đối repo tồn tại. Sai ⇒ exit 2, stderr không in nội dung config.
  - Tick: từng job theo thứ tự ⇒ subprocess `[PHP_BINARY, <repo>/<path>, ...args]`, drain non-blocking, timeout ⇒ SIGKILL + reap có hạn 5 s, kết quả `int` hoặc `'timeout'`; log D7; heartbeat D7 qua `<heartbeat>.tmp` + `rename`.
  - `--once` ⇒ một tick, exit 0 nếu mọi job 0, ngược lại 1. Mặc định ⇒ lặp, ngủ `max(0, interval - elapsed)`.
  - `--health [--max-age=N]` ⇒ 0 nếu heartbeat tồn tại, JSON có `at`/`pid`, `time() - filemtime() <= N`; ngược lại 1.
- Consumes: `ProcessRunnerTrait` (S1), `HoldFixtureTrait` như `ExpireHoldsCliTest`.

- [ ] **Step 1: Viết `SchedulerLoopTest` (đỏ).** Mỗi test tạo thư mục tạm riêng (dọn trong `tearDown`), ghi config PHP trỏ `scheduler_fake_job.php`; chạy qua `runProcess(..., timeoutSec: 20)`.
  ```php
  testOnceRunsEveryJobAndWritesHeartbeat()        // ok ⇒ exit 0; heartbeat jobs {"ok":0}, pid int; stdout '[scheduler] job=ok exit=0'
  testFailingJobDoesNotStopLaterJobs()            // [fail, ok] ⇒ exit 1; heartbeat {"fail":3,"ok":0}
  testHungJobIsKilledAfterTimeout()               // job_timeout 1, sleep ⇒ elapsed < 1 + 5 + 3; heartbeat {"sleep":"timeout"}; exit 1; !file_exists("/proc/<pid>")
  testJobOutputIsNotRelayedUnlessCounters()       // print ⇒ stdout chứa 'expired_holds=3 showtimes=1', không 'f1dSECRET'
  testHealthReportsFreshStaleMissingAndCorrupt()  // --health: vừa ghi ⇒ 0; touch -600 s ⇒ 1; thiếu ⇒ 1; JSON hỏng ⇒ 1
  testInvalidArgumentsAndConfigExit2()            // '--bogus' ⇒ 2; interval 0 ⇒ 2; tên 'Bad Name' ⇒ 2
  ```
- [ ] **Step 2: Chạy đỏ** — `P vendor/bin/phpunit tests/Unit/Bin/SchedulerLoopTest.php` ⇒ 6 FAIL vì `Could not open input file: …bin/scheduler.php`. Lý do khác ⇒ dừng.
- [ ] **Step 3:** viết `config/scheduler.php`, `bin/scheduler.php`.
- [ ] **Step 4: Chạy xanh** — `OK (6 tests, …)`, 0 skipped.
- [ ] **Step 5: `SchedulerCliTest`.**
  ```php
  testSchedulerExpiresHoldWithoutRequest()
      // fixture HoldFixtureTrait (cleanup sẵn có): 1 hold forceExpired + 1 hold còn hạn
      // runProcess([PHP_BINARY, 'bin/scheduler.php', '--once', "--heartbeat={$tmp}"], [], [], 60) ⇒ exit 0, !timedOut
      // stdout '[scheduler] job=expire-holds exit=0' + 'expired_holds=1 showtimes=1'
      // hold quá hạn 'expired', ghế 'available'; hold còn hạn 'active', ghế 'held'
      // heartbeat jobs == {"expire-holds":0}; time() - filemtime($tmp) <= 5
  ```
  Không có RED riêng (bằng chứng đỏ scheduler ở Step 2). `P vendor/bin/phpunit tests/Integration/Hold/SchedulerCliTest.php` ⇒ `OK (1 test, …)`.
- [ ] **Step 6: Compose.**
  - `compose.yaml`: `scheduler`: `image: cinema_booking_app:dev`, `command: ["php", "bin/scheduler.php"]`, `working_dir: /var/www/html`, volume `./:/var/www/html`, env DB/app giống `app` (kể cả `CINEMA_APP_KEYS`), `depends_on: db: service_healthy`, `restart: unless-stopped`, không `ports`, `healthcheck: ["CMD", "php", "bin/scheduler.php", "--health", "--max-age=90"]` (interval 30s, timeout 10s, retries 3, start_period 45s), network `cinema_net`.
  - `compose.verify.yaml`: `scheduler` tương tự với env verify, `profiles: ["scheduler"]`, network `verify_net`, comment tiếng Việt D8. Không `container_name`.
- [ ] **Step 7 (kiểm source tĩnh trên host, không chạy Docker; r6):** **không** chạy `docker compose … config` (quy tắc bảo vệ `.env`, mục Disposable stack script). Chỉ đọc hai file YAML bằng Read/grep, xác nhận:
  - `compose.verify.yaml`: dưới `services:` có đúng ba khóa cấp 2 `app`, `db`, `scheduler`; khối `scheduler` có `profiles: ["scheduler"]`, `image: cinema_booking_app:dev`, `command: ["php", "bin/scheduler.php"]`, healthcheck `["CMD", "php", "bin/scheduler.php", "--health", "--max-age=90"]`, `CINEMA_VERIFY_STACK: "1"`, `CINEMA_DB_NAME: cinema_booking_test`, network `verify_net`, **không** `container_name`, **không** `ports`; `app`/`db` **không** có `profiles`.
  - `compose.yaml`: dưới `services:` có `app`, `db`, `scheduler`; khối `scheduler` **không** có `profiles`, có `restart: unless-stopped`, cùng `command`/healthcheck như trên, network `cinema_net`, không `ports`.
  - Đây chỉ là bằng chứng tĩnh; Compose thật phân giải profile được chứng minh ở S5 Step 4 (`"${DCPS[@]}" up -d scheduler` thành công và `"${DCP[@]}" up -d app` không tạo `scheduler`).

---

### S5: Verification + disposable stack + bàn giao

- [ ] **Step 1:** V3/V4.
- [ ] **Step 2 — full suite ×2 trên verify stack dùng chung (duyệt riêng):** trước mỗi lần `docker compose … ps` không có `scheduler`. Chạy lệnh S0 Step 4 hai lần ⇒ `f1d-suite-1.log`, `f1d-suite-2.log`.
  Expected: cả hai exit 0, `OK (N tests, M assertions)` (không "but", 0 skipped), **N, M giống hệt**. N = N_baseline − 2 + 4 (`ProcessRunnerTraitTest`) + 6 (`SchedulerLoopTest`) + 1 (`SchedulerCliTest`). Lệch ⇒ dừng, báo cả hai log, không chạy lần 3.
  **Kết quả r9 (FAIL, ghi nhận):** `OK (1769 tests, 24681 assertions)` / `OK (1769 tests, 24680 assertions)`; chẩn đoán JUnit r3 quy về `LogLeakTest::testQueryStringSentinelsNotInAccessLog` 25 → 24 (Delta r10). Không chạy lại Step 2 cũ; acceptance lại ở Step 2c.

#### S5a — `LogLeakTest` assertion tất định (r10)

**Files:** Modify `tests/Integration/Security/LogLeakTest.php` — **chỉ** `newLogBytes()`.

**Thiết kế (đề xuất, chờ duyệt):**
```php
$handle = fopen($file, 'rb');
if ($handle === false) {
    $this->fail("Không mở được log {$file}");   // fail-closed ngay, trước fseek/read
}
```
- Bỏ `assertIsResource($handle)`; `fopen` lỗi vẫn fail ngay (không im lặng, không trả chuỗi rỗng) ⇒ không làm yếu kiểm tra.
- Giữ nguyên: `clearstatcache()`, `fseek` theo offset, `try/finally fclose`, mọi assertion security (`assertSentinelAbsentFromLogs`, `assertNoFullClientIp`, `assertNoCookie`, regex IP trong `waitForMarkedLine`), positive control (`waitForMarkedLine`/`waitForErrorLine` phải thấy dòng mục tiêu), `errorLogBarrier()`, deadline 2000 ms, `usleep(50_000)`, `fail` khi hết hạn, `setUp` (offset, guard verify stack).
- Không thêm assertion bù, không đổi số poll, không thêm seam, không sửa caller hay test khác. Tổng assertion của `LogLeakTest` (và full suite) sẽ **giảm** và trở nên tất định; acceptance là "hai lượt giống hệt", không phải một con số cố định.

- [ ] **Step 2a — proof trước sửa (duyệt riêng):** `P vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete --log-junit /tmp/<tag>-pre-<n>.xml tests/Integration/Security/LogLeakTest.php` **3 lần** (JUnit ở `/tmp` container, copy ra scratchpad + so SHA-256, dọn file tạm như `f1d-s5-diag-junit.sh`). Ghi `assertions` từng testcase mỗi lần. Lệch giữa các lần ⇒ bằng chứng đỏ; không lệch ⇒ ghi "không quan sát được lệch trong 3 lần", **không** coi là bằng chứng ngược (bằng chứng đỏ chính là r3).
- [ ] **Step 2b — sửa + proof sau sửa (duyệt riêng):** sửa `newLogBytes()` theo thiết kế; đọc lại source xác nhận nhánh `fopen === false` gọi `fail()` trước `fseek`/`stream_get_contents` (SOURCE_INSPECTION, không ghi file thử). Chạy cùng lệnh Step 2a **3 lần** ⇒ cả 3 exit 0, `OK (N tests, M assertions)`, 0 skipped/warning/risky, `assertions` **từng testcase** giống hệt giữa 3 lần. Rồi V3/V4 cho path mới (`php -l` + SHA-256 host = container `LogLeakTest.php`).
- [ ] **Step 2c — acceptance lại full suite ×2 (duyệt riêng):** script mới (tên artifact mới, không ghi đè `f1d-suite-1/2.log`), cùng tiêu chí Step 2 + `--log-junit` mỗi lượt: hai lượt exit 0, `OK (1769 tests, M assertions)` với **M giống hệt**, và JUnit per-testcase giống hệt (0 testcase lệch). Lệch ⇒ dừng, báo testcase lệch, không chạy lượt 3. Step 2c PASS mới tính V8 đạt.
- [ ] **Step 3:** rà bằng chứng 7.2 (D11): `P vendor/bin/phpunit --list-tests | grep -i csrf` ⇒ ghi danh sách vào HANDOFF cùng hai dòng tóm tắt suite.
#### S5b — `007 down` giữ index cho FK `showtime_id` (r12)

**Files:** Modify `database/migrations/2026_11_03_007_seat_holds_active_session.down.sql` — **chỉ** file này. Không sửa `007 up`, migrator, `FreshDatabaseTest`, test khác, script cũ.

**Bằng chứng đỏ:** đã có — `f1d-disposable-cbf1dd20261113084510f270-destructive.log` (SHA-256 `165d7619…dc11`, ERROR 1553). Harness đỏ/xanh = `FreshDatabaseTest::testMigrateUpDownUpCycleOnFreshDatabase` trên disposable stack; không chạy lại đỏ.

**Nội dung đề xuất (writer Sol viết; comment tiếng Việt):**
```sql
-- (giữ header hiện có, sửa câu mô tả cho đúng hai bước bên dưới)
SET time_zone = '+00:00';

-- Sau 007 up, MySQL đã bỏ index ngầm `fk_seat_holds_showtime` (do 003 tạo) vì UQ
-- (showtime_id, active_session_id) thay được ⇒ FK đang dựa vào UQ; DROP INDEX trực
-- tiếp lỗi 1553. Gỡ FK trước, rồi một câu gỡ UQ + cột và tạo lại FK y hệt 003 để
-- MySQL tạo lại index ngầm cùng tên (up lần sau lại tự bỏ ⇒ chu kỳ lặp được).
-- shortcut: giữa hai câu bảng không có FK showtime (implicit commit); chỉ chạy down khi không có ghi đồng thời — cần migration bù nếu phải rollback trên DB đang phục vụ.
ALTER TABLE seat_holds DROP FOREIGN KEY fk_seat_holds_showtime;

ALTER TABLE seat_holds
    DROP INDEX uq_seat_holds_showtime_active_session,
    DROP COLUMN active_session_id,
    ADD CONSTRAINT fk_seat_holds_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT;
```
Không `SET FOREIGN_KEY_CHECKS`, không `IF EXISTS`, không `ALGORITHM=`, không đặt `index_name` cho FK.

- [ ] **Step 4a — sửa (writer Sol, chỉ ghi file, không runtime):** ghi nội dung trên.
- [ ] **Step 4b — kiểm tĩnh trên host (không Git/Docker/DB):** `sha256sum` `007 up` = `85e9e5f637a4bf946284acc228c0c0e10ceb6e84643957c624cfb6bc4bd11de2` (không đổi); `007 down` ≠ `5920a5a0…fd54`, ghi SHA-256 mới (`D13_DOWN_SHA`); grep `007 down`: đúng 2 câu `ALTER TABLE seat_holds`, đúng 1 `DROP FOREIGN KEY fk_seat_holds_showtime`, đúng 1 `ADD CONSTRAINT fk_seat_holds_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id)`, có `ON DELETE RESTRICT ON UPDATE RESTRICT`, 0 `FOREIGN_KEY_CHECKS`, 0 `IF EXISTS`, đúng 1 dòng `shortcut:`. Đối chiếu định nghĩa FK với `003 up:72-73` (cùng cột/đích/rule).
- [ ] **Step 4c — V4 bổ sung (duyệt Docker exec riêng):** SHA-256 host = container cho `007 down` và `007 up` (đọc file, không DB). **Không** chạy `migrate` trên stack dùng chung.

- [x] **Step 4 — disposable stack (duyệt riêng, lifecycle + DB + `down -v`):** (r12) chạy `f1d-disposable-r3.sh` (script **mới** ở scratchpad phiên thực thi; khung mục dưới, bước 6.4 r12) đúng một lần, sau S5b Step 4a–4c, capture `f1d-disposable-r3-wrapper.stdout`/`.stderr`. Kết quả phải có:
  - destructive `OK (3 tests, …)` (r14, `f1d-disposable-r5.sh`; r3/r4: `OK (2 tests, …)`);
  - chu kỳ schema 007 (bước 6.4 r12): `F0 = F0b = F0c`, `F1 = F1b = F1c`, đúng ba dấu hiệu F0/F1, status cuối 8 applied/0 pending;
  - scheduler: `healthy`; ≥ 2 heartbeat liên tiếp có `at` cách nhau 25–45 s, **cùng** `pid`, container ID + StartedAt không đổi; log có `[scheduler] job=expire-holds exit=0`;
  - process (r5): `"${DCPS[@]}" top scheduler` lấy mẫu 3 lần cách 2 s; mỗi mẫu đúng 1 CMD `php bin/scheduler.php`, ≤ 1 `/usr/local/bin/php /var/www/html/bin/expire-holds.php`, ≤ 1 `php bin/scheduler.php --health --max-age=90`, không CMD nào khác; sau `"${DCPS[@]}" stop scheduler`: `State.Running=false`, `"${DCPS[@]}" ps -q --status running scheduler` rỗng;
  - trap: diagnostics (`"${DCPS[@]}" ps -a`/`logs`) đã lưu ở `$SCRIPT_DIR` (scratchpad), `"${DCPS[@]}" down -v --remove-orphans` xong, postcheck 0 container/network/volume mang label project; `SCRIPT_EXIT` = primary exit code; `GIT_OPTIONAL_LOCKS=0 git -C "$REPO_DIR_WIN" status --porcelain=v1 -uall` sau script trùng trước script (không path mới).
  **Kết quả r10 (FAIL, ghi nhận):** `f1d-disposable.sh` (`1b1834a4…bba4`) exit 1 tại Git preflight (`git -C` nhận `/c/…`), trước trap/`owned=1`, không lifecycle (Delta r11). Không retry, không cleanup bổ sung; chạy lại bằng `f1d-disposable-r2.sh`.
  **Kết quả r11 (FAIL, ghi nhận):** `f1d-disposable-r2.sh` (`8b40951f…c0f5`, project `cbf1dd20261113084510f270`) exit **83** ở 6.3 destructive: `Tests: 2, Assertions: 21, Failures: 1.`, `007 down` ERROR 1553 (Delta r12). Cleanup PASS (0 resource, shared/git unchanged). 6.4–6.7 (scheduler) chưa chạy. Không retry r2; chạy `f1d-disposable-r3.sh` sau S5b.
  **Kết quả r12 (FAIL, ghi nhận):** `f1d-disposable-r3.sh` (`3c55b7c8…e08f`, project `cbf1dd202611131255344d8d`) exit **88** ở 6.7 (parser `top`, Delta r13); 6.1–6.6 PASS; cleanup PASS. Không retry r3; chạy `f1d-disposable-r4.sh` (r13) đúng một lần sau khi duyệt hash + self-check awk.
  **Kết quả r13 (PASS, 14/11/2026):** `f1d-disposable-r4.sh` (`8b543fa7676d8fe929480a9847731402cc1312e0169ecd5dd148d9b757acd083`, 21143 B; self-check `f1d-r4-selfcheck.sh` `0ac0a650…4e32` S1–S6 PASS). Hai lần khởi chạy dừng ở preflight **trước trap/`owned=1`, không lifecycle**, không phải lỗi script: #2 exit 80 (Docker Engine chưa chạy; wrapper `76f5537e…0c36`/`e9133cf1…f7cc`), #2b exit 80 (stack dùng chung đã dừng sau khi Docker Desktop khởi động lại ⇒ `shared_identity` fail-closed; wrapper `7e9178c6…7abe`/stderr rỗng). Người dùng tự `start db app` stack dùng chung (không `up`/`down`). Lần #2c, project `cbf1dd20261114081843c5f4`, uuid `04dab6ca-e004-11f1-8eb4-4218f221ca8b`, `SCRIPT_EXIT=0`: preflight (`git_lines=37`), 6.1, 6.1b, 6.2, 6.3 `OK (2 tests, 28 assertions)`, 6.4 hai chu kỳ F0 `7ed05db4…8343` / F1 `39f9cb48…473b`, 6.5 healthy, 6.6 heartbeat `08:20:02Z`→`08:20:32Z` (30 s) cùng `pid=1` + `job=expire-holds exit=0`, 6.7 `headers=1 main=1 job=0 health=0 bad=0` ×3 + stop; `CLEANUP PASS containers=0 networks=0 volumes=0 shared=unchanged git=unchanged`; `F1D DISPOSABLE PASS`. Wrapper stdout `2c42e265…0888`, stderr `d703f937…3fce`; destructive.log `16a4280b…9087`; top-1/2/3 `ea7665ac…f816`; postcheck `6e7c628f…04c6`. ⇒ **V9 đạt; S5 Step 4 đạt.**
- [ ] **Step 5:** `TASKS.md` 13.4 → 🔄 "implementation verified, chờ Codex review", `HANDOFF.md` snapshot; G2; R1; bàn giao Codex.

---

## Disposable stack script (`f1d-disposable.sh`, scratchpad của phiên thực thi; viết + SHA-256 + duyệt trước khi chạy) — r7

**r12:** lần chạy kế tiếp là script **mới** `f1d-disposable-r3.sh` (tạo trong scratchpad của phiên thực thi theo contract r7: điền `SCRATCHPAD_RAW`, `bash -n`, SHA-256, duyệt sau khi điền), giữ nguyên toàn bộ khung r2 (prefix r8/r11, `inv()`, `owned`, trap, cleanup) và chỉ thay bước 6.4 theo r12. Không sửa/chạy lại `f1d-disposable.sh` hay `f1d-disposable-r2.sh`.

**Khung bắt buộc:**
- Ngay sau shebang: `set -Eeuo pipefail`; `export LC_ALL=C MSYS_NO_PATHCONV=1`.
- **Scratchpad = template của phiên thực thi (r7):** trong plan, `SCRATCHPAD_RAW` là placeholder `<<SCRATCHPAD_PHIEN_THUC_THI>>`. Khi tạo script, writer **điền chính xác** absolute path scratchpad mà system prompt của **phiên đang thực thi** cấp (dạng Git Bash `/c/…`). **Không** tự dò (`ls`/`find` thư mục Temp, `$TMP`/`$TEMP`, đọc HANDOFF), **không** fallback, **không** dùng scratchpad phiên cũ. Script chỉ được trình duyệt khi `grep -c '<<\|>>'` trên dòng `SCRATCHPAD_RAW` = 0, `bash -n` OK, kèm SHA-256 đầy đủ; người dùng duyệt **sau khi** path thật đã được điền. Ngay trước khi chạy, so `sha256sum` với hash đã duyệt; lệch ⇒ không chạy. Phiên thực thi khác phiên tạo script ⇒ tạo lại script với scratchpad mới, hash + duyệt lại.
- **Chuẩn hoá đường dẫn (Git Bash, dạng `/c/…`):**
  ```bash
  SCRATCHPAD_RAW='<<SCRATCHPAD_PHIEN_THUC_THI>>'          # điền tay khi tạo script, không tính toán
  case "$SCRATCHPAD_RAW" in
    ''|*'<<'*|*'>>'*|*'..'*) echo "boundary: SCRATCHPAD_RAW chưa điền/không hợp lệ"; exit 79 ;;
    /*) ;;
    *) echo "boundary: SCRATCHPAD_RAW không tuyệt đối"; exit 79 ;;
  esac
  REPO_DIR="$(cd /c/Users/KhangNguyen/Downloads/cinema_booking && pwd -P)" || { echo "boundary: REPO_DIR"; exit 79; }
  REPO_DIR_WIN="$(cd "$REPO_DIR" && pwd -W)"            || { echo "path: pwd -W lỗi"; exit 79; }          # r8: docker.exe; r11: và git -C
  case "$REPO_DIR_WIN" in ''|*'..'*) echo "path: REPO_DIR_WIN rỗng/có .."; exit 79 ;; esac
  [[ "$REPO_DIR_WIN" =~ ^[A-Za-z]:/ ]] || { echo "path: REPO_DIR_WIN không phải Windows absolute"; exit 79; }
  SCRATCHPAD_DIR="$(cd "$SCRATCHPAD_RAW" && pwd -P)"     || { echo "boundary: SCRATCHPAD_DIR không tồn tại"; exit 79; }
  SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd -P)"         || { echo "boundary: SCRIPT_DIR"; exit 79; }
  ```
  `cd` chỉ trong subshell `$(…)`; script **không** `cd` vào repo. Ba biến non-empty, bắt đầu bằng `/`, không chứa `..`.
- **Boundary theo path component:**
  ```bash
  is_within() { case "$1" in "$2"|"$2"/*) return 0 ;; *) return 1 ;; esac; }
  [ "$SCRIPT_DIR" = "$SCRATCHPAD_DIR" ] || { echo "boundary: SCRIPT_DIR != SCRATCHPAD_DIR"; exit 79; }
  if is_within "$SCRIPT_DIR" "$REPO_DIR"; then echo "boundary: SCRIPT_DIR nằm trong repo"; exit 79; fi
  ```
  Mọi exit 79 xảy ra ở preflight, **trước** trap và trước mọi lệnh Docker (`owned=0`).
- **`.env` (secret):** preflight chỉ kiểm `[ -f "$REPO_DIR/.env" ] && [ -r "$REPO_DIR/.env" ]`. **Không** `cat`/`grep`/`source`/hash/log nội dung; **không** chạy `docker compose … config` (in giá trị đã nội suy). Diagnostics chỉ gồm `ps -a` và `logs` của container.
- **Một cách gọi duy nhất (đường dẫn tuyệt đối), ba prefix cố định:**
  ```bash
  COMPOSE_BASE=(docker compose --project-directory "$REPO_DIR_WIN" --env-file "$REPO_DIR_WIN/.env" -f "$REPO_DIR_WIN/compose.verify.yaml")   # r8: path host cho docker.exe = REPO_DIR_WIN
  DCP=("${COMPOSE_BASE[@]}" -p "$P")                       # chỉ db, app, destructive, migrate
  DCPS=("${DCP[@]}" --profile scheduler)                   # MỌI thao tác scheduler + mọi down/diagnostics
  DCS=("${COMPOSE_BASE[@]}" -p cbcancelapiverify20261030a) # chỉ đọc identity stack dùng chung (ps -q)
  ```
  - Git (r11): chỉ helper `git_status() { GIT_OPTIONAL_LOCKS=0 git -C "$REPO_DIR_WIN" status --porcelain=v1 -uall; }` — `REPO_DIR_WIN` vì `MSYS_NO_PATHCONV=1`; không lệnh git nào khác.
  - Không lệnh compose trần nào; mọi lệnh compose bắt đầu bằng `"${DCP[@]}"`, `"${DCPS[@]}"` hoặc `"${DCS[@]}"`.
- **Artifact:** mọi file ghi ra là `"$SCRIPT_DIR/f1d-disposable-$P-<tên>.<ext>"`; không ghi dưới `REPO_DIR`.
- `inv()` — wrapper cho **mọi** lệnh inventory (`docker ps -aq --filter …`, `docker network ls -q --filter …`, `docker volume ls -q --filter …`, `docker image inspect …`, `docker inspect …`, `"${DCP[@]}" ps -q …`, `"${DCPS[@]}" ps -q …`, `"${DCPS[@]}" top …`, `"${DCS[@]}" ps -q …`): chạy, bắt exit code; ≠ 0 ⇒ in lỗi + `exit 80`. Output rỗng chỉ là "không có resource" khi exit code = 0.
- `owned=0` lúc đầu.

**Thứ tự:**
1. **Tên project:** `P=cbf1dd$(date -u +%Y%m%d%H%M%S)$(od -An -N2 -tx1 /dev/urandom | tr -d ' \n')`; assert `^cbf1dd[0-9]{14}[0-9a-f]{4}$` và khác `cbcancelapiverify20261030a`; rồi mới dựng `DCP`/`DCPS`.
2. **Preflight (CHƯA có trap, CHƯA owned):** boundary đạt; `.env` tồn tại + đọc được (không xuất nội dung); qua `inv()`: container/network/volume mang `label=com.docker.compose.project=$P` đều rỗng; image `cinema_booking_app:dev` tồn tại; identity stack dùng chung (`"${DCS[@]}" ps -q db|app` + `docker inspect` ID + StartedAt) ghi vào `"$SCRIPT_DIR/f1d-disposable-$P-shared-before.txt"`; `git_status` (r11) ghi vào `"$SCRIPT_DIR/f1d-disposable-$P-git-before.txt"`. Lệch ⇒ `exit` ngay.
3. **Cài trap:** chỉ sau khi bước 2 đạt: `trap on_exit EXIT`.
4. **Xác lập ownership:** `owned=1` ngay **trước** `"${DCP[@]}" up -d --wait db`.
5. **`on_exit`:**
   - `rc=$?` (primary) rồi `set +e` trong hàm.
   - `owned=0` ⇒ không gọi lệnh compose nào, `exit $rc`.
   - `owned=1` ⇒ `"${DCPS[@]}" ps -a` + `"${DCPS[@]}" logs --no-color --tail 200` vào `"$SCRIPT_DIR/f1d-disposable-$P-diag.log"` ⇒ `"${DCPS[@]}" down -v --remove-orphans` ⇒ postcheck (kiểm exit code từng lệnh) label rỗng cho container/network/volume ⇒ so identity stack dùng chung (`"${DCS[@]}"`) với `…-shared-before.txt` ⇒ so `git_status` (r11) với `…-git-before.txt`.
   - Cleanup đạt ⇒ `exit $rc`. Cleanup lỗi mà `rc=0` ⇒ `exit 70`. Cleanup lỗi mà `rc≠0` ⇒ in lỗi cleanup, `exit $rc`.
6. **Các bước chính (sau owned=1; mỗi lệch ⇒ `exit` mã riêng 81–89, trap dọn):**
   1. `"${DCP[@]}" up -d --wait db` ⇒ `"${DCP[@]}" up -d app` (không `--build`); ghi resource theo label (qua `inv()`) vào `"$SCRIPT_DIR/f1d-disposable-$P-resources.txt"`.
   2. UUID: `"${DCP[@]}" exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -e "SELECT @@server_uuid"'` (mật khẩu chỉ ở env container, không qua script); assert canonical và khác `ac980b57-d44b-11f1-bed6-eea7761b6d84`.
   3. Destructive: `"${DCP[@]}" exec -T -e CINEMA_VERIFY_SERVER_UUID="$U" -e CINEMA_DESTRUCTIVE_DB_OK=1 app vendor/bin/phpunit -c phpunit.destructive.xml --display-skipped` ⇒ exit 0 + `OK (3 tests,` (r14/r5; r3/r4: `OK (2 tests,`) (log `"$SCRIPT_DIR/f1d-disposable-$P-destructive.log"`).
   4. **(r12) Chu kỳ schema 007 trên disposable DB** (DB rỗng sau tearDown của 6.3; mọi lệnh qua `"${DCP[@]}" exec -T app php bin/migrate.php …`, mỗi lệnh exit 0, lệch ⇒ exit mã mới **90–93**, không tái dùng 81–89; `V6=2026_10_23_006_showtime_seats_row_index_snapshot` — **phải** là version đầy đủ, vì `--to` so `strcmp` nên tiền tố ngắn `…_006` sẽ rollback cả 006):
      - Fingerprint `fp <tag>` ghi `"$SCRIPT_DIR/f1d-disposable-$P-schema-<tag>.txt"` qua `"${DCP[@]}" exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -B -e "…"'` (mật khẩu chỉ trong env container): `SHOW CREATE TABLE cinema_booking_test.seat_holds`; `information_schema.STATISTICS` của `seat_holds` (`INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE`, ORDER BY 1,2); `information_schema.REFERENTIAL_CONSTRAINTS` của `seat_holds` (`CONSTRAINT_NAME, REFERENCED_TABLE_NAME, UPDATE_RULE, DELETE_RULE`, ORDER BY 1). Chỉ đọc schema; không SELECT dữ liệu.
      - a. `up --to=$V6` ⇒ `status` 6 applied/2 pending ⇒ `fp F0`. Dấu hiệu F0: có `KEY \`fk_seat_holds_showtime\` (\`showtime_id\`)`, có `CONSTRAINT \`fk_seat_holds_showtime\` FOREIGN KEY (\`showtime_id\`) REFERENCES \`showtimes\` (\`id\`)`, không `active_session_id`; REFERENTIAL_CONSTRAINTS dòng `fk_seat_holds_showtime showtimes RESTRICT RESTRICT`.
      - b. `up` ⇒ 8 applied ⇒ `fp F1`. Dấu hiệu F1: có `uq_seat_holds_showtime_active_session`, có `active_session_id`, **không** có `KEY \`fk_seat_holds_showtime\``, vẫn có constraint `fk_seat_holds_showtime` RESTRICT/RESTRICT.
      - c. `down --to=$V6` ⇒ stdout có `rolled back 2026_11_04_008…` và `rolled back 2026_11_03_007…`, `status` 6/2 ⇒ `fp F0b`; `cmp F0 F0b`.
      - d. `up` ⇒ `fp F1b`; `cmp F1 F1b` (chứng minh index ngầm được MySQL bỏ lại, không index thừa).
      - e. `down --to=$V6` lần 2 ⇒ `fp F0c`; `cmp F0 F0c` (chứng minh không trùng tên index/1061 ở chu kỳ thứ hai).
      - f. `up` ⇒ `fp F1c`; `cmp F1 F1c`; `status` 8 applied, 0 pending. Ghi SHA-256 F0/F1 vào wrapper stdout.
      Bước này thay `migrate up` cũ của 6.4; scheduler (6.5–6.7) chạy trên schema sau 6.4f, không đổi tiêu chí.
   5. `"${DCPS[@]}" up -d scheduler`; poll `"${DCPS[@]}" ps scheduler` ≤ 120 s tới `healthy`; ghi container ID (`"${DCPS[@]}" ps -q scheduler` qua `inv`) + StartedAt.
   6. Heartbeat A (`"${DCPS[@]}" exec -T scheduler cat /tmp/cinema-scheduler.heartbeat`); poll ≤ 60 s tới khi `at` đổi ⇒ B; assert `pid` A = B, chênh `at` 25–45 s, container ID + StartedAt không đổi; `"${DCPS[@]}" logs scheduler` có `job=expire-holds exit=0`.
   6.1b. **(r13, thay S5b Step 4c)** `"${DCP[@]}" exec -T app sha256sum <007 up> <007 down>` = hằng `UP007_SHA`/`DOWN007_SHA` (preflight đã kiểm hash host trước trap); lệch ⇒ exit 81.
   7. **Process allowlist:** `"${DCPS[@]}" top scheduler` 3 lần cách 2 s (qua `inv`). (r13) Header nhận cả hai định dạng: khối cũ `UID PID PPID C STIME TTY TIME CMD` và bảng gộp `SERVICE # UID PID PPID C STIME TTY TIME CMD` (cột SERVICE của mỗi dòng phải = `scheduler`, khác ⇒ bad); mỗi mẫu đúng 1 header. Mỗi mẫu, cột CMD từng dòng phải thuộc đúng tập: `php bin/scheduler.php` (đúng **1**), `/usr/local/bin/php /var/www/html/bin/expire-holds.php` (≤ 1), `php bin/scheduler.php --health --max-age=90` (≤ 1); khác ⇒ fail. Rồi `"${DCPS[@]}" stop scheduler`; assert `State.Running=false` và `"${DCPS[@]}" ps -q --status running scheduler` rỗng.
   8. `exit 0` (trap dọn).

---

## Git preflight / postflight / commit gate

Cùng cơ chế F1c (G1/G2 chỉ đọc; mutation duy nhất `git add` + `git commit` ở G3, duyệt trong lượt; fail-closed).

- **A18:** baseline `f1c-a18-baseline.sha` (`b997f27b52095224dac9a1939a890a970ec4edfed5a384aa15b21edc534fc30b`) và `f1c-status-baseline.txt` (`dca6fbebcb1d6d13bf62bf66fb556f1c123ef7a04fdcabb36c451d4573f39b76`); **SL** `!!`, `ls-files` rỗng, không đọc/hash. **r7:** nội dung hai baseline được **nhúng nguyên văn** trong script G1/G2 của phiên thực thi (scratchpad của phiên đó) và script kiểm SHA-256 đầy đủ của nội dung nhúng trước khi so; không đọc file từ scratchpad phiên khác.
- **G1 (trước S0):** branch `feature/f1d-suite-safety`; HEAD = `main` = `9a48fd8a1f0ccc06d60d243b08b99fe190c4a041` (`H0`); index rỗng; status = A18 + `?? docs/plans/2026-11-06-f1d-suite-safety.md` = **19**; hash A18 = baseline.
- **G2 (S5 Step 5; r12):** HEAD = `H0`; index rỗng; status = **39** dòng = S0 ∪ E, E **20**:
  - ` M` ×11: `tests/Integration/Auth/RateLimitTest.php`, `phpunit.xml`, `tests/Integration/Database/Wave1Test.php`, `tests/Integration/Seed/SeedCliGuardTest.php`, `bin/expire-holds.php`, `compose.yaml`, `compose.verify.yaml`, `tests/Integration/Security/LogLeakTest.php`, `database/migrations/2026_11_03_007_seat_holds_active_session.down.sql` (r12), `TASKS.md`, `HANDOFF.md`. `007 up` **không** được xuất hiện trong status.
  - `??` ×9: `tests/Support/ProcessRunnerTrait.php`, `tests/Support/scheduler_fake_job.php`, `tests/Unit/Support/ProcessRunnerTraitTest.php`, `tests/Integration/Destructive/FreshDatabaseTest.php`, `phpunit.destructive.xml`, `bin/scheduler.php`, `config/scheduler.php`, `tests/Unit/Bin/SchedulerLoopTest.php`, `tests/Integration/Hold/SchedulerCliTest.php`.
  - Hash A18 = G1; SL đạt; `git diff --check` OK; **không có path nào ngoài A18 + manifest + TASKS/HANDOFF** (status so với tập kỳ vọng, sau cả lượt chạy `f1d-disposable.sh`); `git hash-object` 19 path C1 (r12) ⇒ **R1**. Trước khi S5 Step 5 ghi TASKS/HANDOFF, `git_status` của script r3 kỳ vọng **37** dòng (36 của r2 + `007 down`).
- **G3 (r12):** C1 = 19 path (A ×10, M ×9), blob = R1; sau C1 status **20** (A18 + TASKS + HANDOFF); C2 = 2 path (R2); sau C2 **18**.

---

## Verification (mỗi mục cần duyệt trong lượt chạy)

| # | Lệnh | Đạt khi |
|---|---|---|
| G1 | Git preflight | đủ điều kiện G1 |
| V1 | S0 Step 2–3 | identity đúng; 8 applied/0 pending; 2 test cũ trong list |
| V2 | S0 Step 4 baseline ×2 | exit 0, đúng 2 skipped đã biết; ghi count hai lần |
| V3 | `php -l` **13** file PHP (r10: 12 đã PASS ở S5 Step 1 + `LogLeakTest` ở Step 2b) | `No syntax errors detected` × 13 |
| V4 | SHA-256 host = container **18** path manifest (r12: 17 đã PASS + `007 down` ở S5b Step 4c) + `007 up` = `85e9e5f6…1de2` | 18/18 + up không đổi |
| V5 | mỗi file một process: `ProcessRunnerTraitTest` (×2), `RateLimitTest`, `SchedulerLoopTest`, `SchedulerCliTest`, `Wave1Test`, `SeedCliGuardTest`, `ExpireHoldsCliTest`, `LogLeakTest` (Step 2b, ×3 JUnit) | mỗi file `OK`, 0 skipped/warning/risky |
| V6 | S2 Step 1/4 | sau sửa 3 lần cùng assertion count |
| V7 | S3 Step 3–4 (r14: chạy lại, Delta r14 bước 5) | list mặc định 0; destructive list **3**; không opt-in ⇒ 3 test, **3** failure records guard (chỉ setUp; r9 cũ: 2 test/4 record), DB không đổi |
| V8 | S5 Step 2c full suite ×2 (r10; Step 2 r9 FAIL) | hai lần `OK (1769 tests, M assertions)` giống hệt, 0 skipped, JUnit per-testcase giống hệt |
| V9 | S5 Step 4 disposable (r14: `f1d-disposable-r5.sh` GREEN sau RED; r13 r4 PASS với 2 test bị thay; r1, r2, r3 FAIL; mọi tiêu chí trong **cùng một** lần chạy) | destructive **3/3** (gồm regression ownership); `FreshDatabaseTest` hash host = env = container + `php -l`; chu kỳ schema 007 F0/F1 khớp ×3 (6.4 r12); scheduler healthy + ≥ 2 tick cùng pid; stop sạch; trap dọn; postcheck 0 resource; verify stack dùng chung không đổi |
| G2 | Git postflight | đủ điều kiện G2 |

**Chưa kiểm sau batch (ghi bàn giao):**
- Scheduler trên stack dev (chỉ kiểm source tĩnh `compose.yaml` ở S4 Step 7; không chạy `docker compose … config`).
- Kill scheduler giữa tick rồi restart (H07 — M8a).
- Nhiều instance scheduler đồng thời (không có lock; `expireDueHolds` khóa theo suất nên an toàn dữ liệu, chưa test).
- Tính tất định ngoài 2 lần chạy (race test có thể flaky ở tải khác).
- (r12) `007 down` trên `seat_holds` **có dữ liệu** / có ghi đồng thời (disposable DB không có hold); khoảng không FK giữa hai câu chỉ được nêu ở `shortcut:`, chưa test.
- (r12) Không kiểm `down` trên verify DB dùng chung/dev (cố ý — cấm).
- Trình duyệt thật.

---

## Ngoài phạm vi

- `worker`, `mailpit` (M5a); job `expire-bookings`, `reconcile-payments` (M1a/M2d).
- Sửa guard migrate/seed; migration mới.
- Lock chống chạy song song nhiều scheduler; metrics.
- Sửa code CSRF (7.2 chỉ rà bằng chứng).
- Dọn stack verify cũ khác (vd `cbwave2caseb20261103a`) — không đụng.

## Rủi ro

| Rủi ro | Giảm thiểu |
|---|---|
| Baseline có fail/skip/lệch count ngoài dự kiến | D10: dừng ở S0, báo; không sửa ngoài manifest. |
| Full suite lần 2 khác lần 1 | Dừng, báo cả hai log; không chạy lần 3. |
| `<exclude>`/`--list-tests` khác kỳ vọng | S3 Step 3 kiểm bằng output thật. |
| Disposable stack không được dọn / dọn nhầm | Tên project duy nhất + regex + khác stack dùng chung; preflight label rỗng **trước** trap; `owned=1` mới cho phép `down -v`; trap `down -v` đúng project khi owned; postcheck; hậu kiểm verify stack dùng chung. |
| Lệnh inventory Docker lỗi bị hiểu nhầm là "rỗng" | `inv()` kiểm exit code; lỗi ⇒ exit 80, không tiếp tục. |
| Artifact rơi vào repo | `SCRIPT_DIR` tuyệt đối trong scratchpad, assert ngoài repo; so `git_status` (r11: `GIT_OPTIONAL_LOCKS=0 git -C "$REPO_DIR_WIN" status --porcelain=v1 -uall`) trước/sau script; G2 kiểm không path lạ. |
| Boundary sai do khác dạng đường dẫn (`/c/…` vs `C:/…`) hoặc prefix trùng (`…/scratchpad2`) | Cả ba đường dẫn chuẩn hoá bằng `pwd -P`; `SCRIPT_DIR` phải **bằng** `SCRATCHPAD_DIR`; `is_within()` so theo path component (`"$b"` hoặc `"$b"/*`) cho kiểm ngoài repo. |
| Contract phụ thuộc scratchpad phiên lịch sử / script chạy ở phiên khác (r7) | `SCRATCHPAD_RAW` là template điền tay theo phiên thực thi; placeholder chưa điền, path không tuyệt đối, có `..`, không tồn tại hoặc `SCRIPT_DIR` ≠ `SCRATCHPAD_DIR` ⇒ exit 79 trước trap/Docker; không dò/fallback; hash + duyệt sau khi điền, so hash ngay trước khi chạy; baseline G1/G2 nhúng trong script (hash đầy đủ), không đọc scratchpad cũ. |
| Compose đọc nhầm `.env`/project khi gọi từ scratchpad (r7, r8) | Prefix S0–S5 `DC` có `--project-directory "$REPO_DIR_WIN" --env-file "$REPO_DIR_WIN/.env" -f "$REPO_DIR_WIN/compose.verify.yaml" -p cbcancelapiverify20261030a`; script disposable dùng `COMPOSE_BASE` tương tự. |
| Lệnh compose trỏ nhầm project/file/env | Mọi lệnh qua `DCP`/`DCPS`/`DCS` dựng từ `COMPOSE_BASE` có `--project-directory "$REPO_DIR_WIN" --env-file "$REPO_DIR_WIN/.env" -f "$REPO_DIR_WIN/compose.verify.yaml"` + `-p …`; không có lệnh compose trần. |
| docker.exe hiểu sai path Git Bash `/c/…` thành `C:\c\…` khi `MSYS_NO_PATHCONV=1` (r8 — đã xảy ra ở Nhóm C r7: `couldn't find env file: C:\c\Users\…\.env`, fail-closed trước khi chạm container) | Hai dạng path: `REPO_DIR` (`pwd -P`, `/c/…`) cho bash/`[ -f ]`/boundary/artifact; `REPO_DIR_WIN` (`pwd -W`, `C:/…`) cho path option của docker.exe và (r11) `git -C`. `pwd -W` lỗi, rỗng, có `..` hoặc không khớp `^[A-Za-z]:/` ⇒ exit 79 trước mọi lệnh Docker. Giữ `MSYS_NO_PATHCONV=1` cho path trong container. Kiểm tĩnh: không còn `"$REPO_DIR` (không `_WIN`) trong tham số của `docker compose`. |
| git.exe không tìm thấy repo khi nhận path `/c/…` dưới `MSYS_NO_PATHCONV=1` (r11 — đã xảy ra ở S5 Step 4 r10: `fatal: cannot change to '/c/Users/…'`, fail-closed ở preflight trước trap/`owned=1`) | Mọi `git -C` dùng `REPO_DIR_WIN`; disposable chỉ gọi Git qua helper `git_status` (`GIT_OPTIONAL_LOCKS=0 git -C "$REPO_DIR_WIN" status --porcelain=v1 -uall`); git lỗi ở preflight ⇒ exit trước trap, ở trap ⇒ cleanup fail (exit 70 nếu primary = 0). Kiểm tĩnh: không còn `git -C "$REPO_DIR"` (không `_WIN`) trong script. |
| Lệnh scheduler/down không thấy service có profile | Mọi thao tác scheduler và mọi `down`/diagnostics trong trap dùng `DCPS` (`--profile scheduler`). |
| Secret `.env` bị in/log | Preflight chỉ `-f`/`-r`; cấm `cat`/`grep`/hash/`compose config`; diagnostics chỉ `ps`/`logs` container. |
| Process lạ trong container scheduler | Allowlist CMD chính xác, 3 mẫu. |
| `resetDatabase()` chạy trên DB không phải disposable / để FK tắt | Guard D4 chạy lại trước DDL; `FOREIGN_KEY_CHECKS=1` trong inner `finally`; S3 Step 4 chứng minh guard. |
| Healthcheck `php` mỗi 30 s | Chấp nhận (CLI ngắn, không DB). |
| (r12) Sửa `007` làm `status` DB đã apply báo `MISMATCH` | Checksum chỉ từ up (`bin/migrate.php:255/410/474`); up không đổi byte (S5b Step 4b, V4); G2 cấm `007 up` trong status. |
| (r12) `007 down` để lệch schema (index thừa / trùng tên ở chu kỳ 2) | D13 tạo lại FK để index là **ngầm**; 6.4 r12 so F0/F1 qua 2 chu kỳ. Phương án `ADD INDEX` tường minh bị loại (1061 ở down lần 2). |
| (r12) `007 down` để bảng mất FK | FK tạo lại cùng định nghĩa 003, FK checks = 1 nên kiểm dữ liệu; câu (2) là một ALTER atomic; khoảng hở giữa (1) và (2) ghi `shortcut:`; down bị guard chặn trên dev và plan cấm chạy trên verify dùng chung. Lỗi giữa chừng ⇒ disposable bị trap `down -v`. |
| (r13) Parser harness lệch định dạng output của công cụ (Compose `top`) | Header nhận hai định dạng đã biết; không header ⇒ `headers=0` ⇒ fail-closed (không coi rỗng là đạt); self-check awk trên artifact thật + mẫu xấu trước khi chạy. |
| (r12) `--to` tiền tố ngắn rollback nhầm 006 | Script dùng version đầy đủ `$V6`; 6.4a/c/e kiểm `status` 6/2. |
| Docker Desktop chậm khiến poll healthy/tick vượt hạn | Hạn 120 s/60 s; vượt ⇒ fail, trap dọn, báo diagnostics. |

## Rollback

- **Chưa commit:** người dùng tự quyết `git restore -- <9 path M>` (r12: thêm `007 down`, trả về bản lỗi 1553 nhưng không ảnh hưởng DB đã apply vì checksum chỉ từ up) và xoá **10** file mới (9 code/config/test + plan). Không migration, không dữ liệu verify dùng chung bị đổi (trừ fixture tự dọn). Disposable stack đã bị trap dọn; nếu postcheck báo còn resource ⇒ người dùng duyệt `down -v` đúng project đó.
- **Sau C1/C2:** `git revert` (C2 trước C1), cần duyệt.

## Commit (sau Codex APPROVED + người dùng duyệt)

- **C1 — code** (19 path, r12; body nêu sửa `007 down` giữ index FK `showtime_id`): `feat(ops): add scheduler service and isolate destructive tests from default suite` + `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **C2 — docs:** `TASKS.md` (13.4 ✅, 7.2 ✅ + bằng chứng), `HANDOFF.md`; `docs: close Task 13.4 scheduler and suite safety (F1d)` + Co-Authored-By.
- Không push, không merge trong batch.

## Self-review (r14)

- **Finding coverage:** HIGH ownership/cleanup ⇒ D4 r14 + regression RED/GREEN có child PHPUnit thật (không mô phỏng PHPUnit). Không đổi `resetDatabase()`, guard, FK `finally`, 007, scheduler, script phần khác.
- **An toàn dữ liệu:** RED/GREEN chỉ trên disposable stack (DB mới, sentinel tự tạo); V7 guard-red trên stack dùng chung fail ở kiểm env trước PDO ⇒ không query/DDL.
- **Số liệu thay đổi:** destructive 2 ⇒ 3; V7 4 ⇒ 3 record; V8 không đổi; C1 vẫn 19 path, R1 mới.
- **Trạng thái:** Codex CHANGES_REQUIRED; V9 r13 bị thay; F1 chưa hoàn tất.

## Self-review (r13, lịch sử)

- **r3 FAIL 88 → r13:** root cause là regex header của `TOP_AWK` chỉ nhận định dạng per-container; Compose in bảng gộp có cột `SERVICE #`. Sửa đúng chỗ (regex header + kiểm cột SERVICE), không nới allowlist, không đổi số mẫu hay tiêu chí `stop`.
- **Bằng chứng tách bạch:** source review (pha A, r3 static), runtime r3 (6.1–6.6 PASS, 6.7 FAIL), artifact cũ r1/r2/r3 giữ nguyên. V9 chỉ tính khi một lần chạy r4 đạt toàn bộ.
- **Lệch đã ghi:** S5b Step 4c → 6.1b (an toàn hơn: không exec vào stack dùng chung). Số liệu manifest/C1/G2 không đổi; `git_lines=37` đã khớp kỳ vọng ở runtime r3.
- **Trạng thái:** V8 đạt (24629 ×2); Step 3 PASS; Step 4 chưa đạt; Step 5 chưa bắt đầu; F1 chưa hoàn tất.

## Self-review (r12, lịch sử)

- **S5 Step 4 r2 FAIL → r12:** root cause là `007 down` drop UQ đang là index duy nhất phục vụ `fk_seat_holds_showtime` (index ngầm của 003 bị MySQL bỏ khi 007 up). Sửa ở file dùng chung (`007 down`), không sửa migrator/test/caller; không đổi `007 up` ⇒ checksum DB đã apply không đổi (xác nhận bằng source `bin/migrate.php:255/410/474/577–592`).
- **Chu kỳ up/down/up:** D13 tạo lại FK (không `index_name`) ⇒ index ngầm cùng tên như sau 003; up lần sau lại bỏ ⇒ không index thừa, không 1061 ở down lần 2. Kiểm bằng 6.4 r12 (2 chu kỳ, `cmp` fingerprint) trên disposable stack mới; không down trên shared/dev.
- **Không làm yếu:** FK cùng tên/cột/đích/`RESTRICT`; FK checks không tắt; `FreshDatabaseTest`, acceptance destructive/scheduler, trap/cleanup giữ nguyên.
- **Đồng bộ số:** manifest 18 code/config/test/migration (PHP 13, SQL 1), C1 19 (A10/M9), V3 13, V4 18 (+ up không đổi), G2 39 (E 20), git_status script r3 37, rollback restore 9; G1 19, sau C1 20, sau C2 18; số test 1769 + 2 destructive.
- **Bằng chứng giữ nguyên:** artifact r1 và r2 (bảng Delta r12) không bị sửa/ghi đè; lần sau dùng `f1d-disposable-r3.sh` + `f1d-disposable-r3-wrapper.*`.
- **Trạng thái:** V8 đạt (S5 Step 2c PASS); S5 Step 3 PASS; S5 Step 4 **chưa đạt**; S5 Step 5 **chưa bắt đầu**; S5b chưa thực hiện; chờ Codex review r12.

## Self-review (r11, lịch sử)

- **S5 Step 4 FAIL → r11:** root cause là path Git Bash `/c/…` truyền cho git.exe dưới `MSYS_NO_PATHCONV=1`; sửa ở quy tắc đường dẫn (một helper `git_status` dùng `REPO_DIR_WIN`), không đổi acceptance/ownership/lifecycle/trap/cleanup.
- **Rà toàn plan:** `git -C "$REPO_DIR"` (không `_WIN`) chỉ còn trong Delta r4/r8 và Self-review r4 lịch sử; mọi hướng dẫn hiện hành (prefix S0, S5 Step 4, khung Disposable stack script, Rủi ro) dùng `REPO_DIR_WIN` cho `git -C`.
- **Bằng chứng giữ nguyên:** `f1d-disposable.sh` + 4 artifact lần fail không bị sửa/ghi đè; lần chạy kế tiếp dùng `f1d-disposable-r2.sh` + capture `f1d-disposable-r2-wrapper.*`; artifact theo project mới `f1d-disposable-<P mới>-*`.
- **Trạng thái:** S5 Step 2c PASS (V8), Step 3 PASS; Step 4 chưa đạt; Step 5 chưa bắt đầu.

## Self-review (r10, lịch sử)

- **S5 Step 2 FAIL → r10:** nguồn lệch thứ hai sau `RateLimitTest` (S2) là assertion gián tiếp `assertIsResource` trong `newLogBytes()` của `LogLeakTest`, chạy trong vòng poll. Bằng chứng runtime: JUnit r3 (1 testcase, 25 → 24, delta per-test = delta summary). Sửa ở helper dùng chung, không ở caller; `fopen` lỗi vẫn fail ngay.
- **Không làm yếu:** mọi assertion security, positive control, barrier, deadline, cleanup giữ nguyên; không thêm assertion bù, không ghim một con số tổng.
- **Đồng bộ số:** manifest 17 code/config/test (PHP 13), C1 18 (A10/M8), V3 13, V4 17, G2 38 (E 19), rollback restore 8; G1 19, sau C1 20, sau C2 18, số test 1769 không đổi.
- **Trạng thái:** S5 Step 2 vẫn FAIL; r3 là chẩn đoán; S5 Step 3 chưa bắt đầu; Step 2a–2c cần duyệt riêng từng bước.

## Self-review (r9, lịch sử)

- **Runtime correction S3 Step 4:** kỳ vọng "2 FAIL" của r8 không tính failure của `tearDown`; output thật PHPUnit 10.5.66 = 4 failure records (2 setUp + 2 tearDown), tất cả là guard `CINEMA_DESTRUCTIVE_DB_OK`. Sửa kỳ vọng ở S3 Step 4 và V7; không sửa code/config/test.
- **An toàn dữ liệu:** post-failure audit chỉ đọc PASS (inventory 30 dòng trùng byte-for-byte, hash `bd4c5fcd…d425`; migration 8/8). Step 4 vẫn chưa đạt cho tới khi `f1d-s3-step4b.sh` PASS.
- **Không đổi:** Spec, manifest 17 path C1, `FreshDatabaseTest`, S1/S2/S4/S5, số test, acceptance goal, G1/G2/G3, rollback, prefix r8.

## Self-review (r8, lịch sử)

- **Finding Nhóm C → r8:** root cause (Codex xác nhận): `MSYS_NO_PATHCONV=1` giữ `/c/…` khi truyền cho docker.exe ⇒ `C:\c\…\.env`. Sửa ở contract dùng chung: S0 `DC` và disposable `COMPOSE_BASE` dùng `REPO_DIR_WIN`; `DCP`/`DCPS`/`DCS` dựng từ `COMPOSE_BASE` nên kế thừa; `P` dựng từ `DC` nên S1–S5 kế thừa.
- **Rà toàn plan:** mọi `--project-directory`/`--env-file`/`-f` của Compose trong lệnh được yêu cầu chạy đều dùng `"$REPO_DIR_WIN…"`. `"$REPO_DIR…"` dạng `/c/…` chỉ còn ở `[ -f ]`/`[ -r ]` `.env`, `git -C`, `is_within`, artifact và trong bảng Delta/Self-review lịch sử (r4, r5, r7).
- **Không đổi:** Spec, manifest 17 path C1, số test (+9 mặc định, 2 destructive), G1 19 / G2 37 / sau C1 20 / sau C2 18, rollback, quy tắc cấm `docker compose … config`, `MSYS_NO_PATHCONV=1`, contract scratchpad r7.

## Self-review (r7, lịch sử)

- **Blocker 1 → r7:** S0 định nghĩa `DC`/`P` với `--project-directory`/`--env-file`/`-f` tuyệt đối/`-p`; S1–S5 dùng `P` nên kế thừa; Rủi ro thêm dòng Compose `.env`.
- **Blocker 2 → r7:** không còn path scratchpad phiên cụ thể nào trong plan (chỉ placeholder `<<SCRATCHPAD_PHIEN_THUC_THI>>`); `SCRIPT_DIR` = `SCRATCHPAD_DIR` (bằng nhau, không chỉ "nằm trong"); vẫn kiểm ngoài `REPO_DIR`; fail-closed exit 79 trước trap/Docker; hash + duyệt sau khi điền. Cùng nguyên tắc, baseline A18/status của G1/G2 nhúng trong script, hash đầy đủ.
- **S3:** seed trên DB chưa migrate gọi `bin/seed.php seed`.
- **Không đổi:** Spec, manifest 17 path C1, số test (+9 mặc định, 2 destructive), G1 19 / G2 37 / sau C1 20 / sau C2 18, rollback, quy tắc cấm `docker compose … config`.

## Self-review (r6, lịch sử)

- **Finding r5 → r6 (MEDIUM Standards):** S4 Step 7 không còn chạy `docker compose … config --services`; thay bằng kiểm source tĩnh hai file YAML (Read/grep trên host, không Docker). Bằng chứng runtime phân giải profile chuyển về S5 Step 4 (`DCPS up -d scheduler`; `DCP up -d app` không tạo `scheduler`). Mục "Chưa kiểm" cập nhật theo.
- **Rà toàn plan:** không còn lệnh nào yêu cầu chạy `docker compose … config`; các chỗ còn chữ `compose config` đều là câu **cấm** (Delta r5, khung script, Rủi ro, Self-review r5) hoặc câu nói rõ "không chạy". Không còn lệnh compose nào ngoài khung script thiếu `--project-directory`/`--env-file` mà lại được yêu cầu chạy ở disposable stack.
- **Không đổi:** Spec (APPROVED), manifest 17 path C1, số test (+9 mặc định, 2 destructive), G1 19 / G2 37 / sau C1 20 / sau C2 18, rollback.

## Self-review (r5, lịch sử)

- **Finding r4 → r5:** 1 → `COMPOSE_BASE` (thêm `--project-directory`/`--env-file`), preflight `.env` không xuất nội dung, cấm `compose config`; 2 → `DCPS`, bước 5–7 và `on_exit` dùng `DCPS`, `DCP` chỉ db/app/destructive/migrate; S5 Step 4 đồng bộ.
- **Rà mục script:** mọi lệnh compose bắt đầu bằng `DCP`/`DCPS`/`DCS`; mọi lệnh có `scheduler` dùng `DCPS`; mọi `down` dùng `DCPS`.
- **Spec:** không đổi (Codex Spec APPROVED). Manifest, số test, G1/G2/G3, rollback giữ như r2–r4.

## Self-review (r4, lịch sử)

- **Finding r3 → r4:** MEDIUM → mục Disposable stack script (chuẩn hoá `REPO_DIR`/`SCRIPT_DIR`/`SCRATCHPAD_DIR`, `is_within()`, `git -C "$REPO_DIR"`, mảng `DCP`/`DCS`, artifact dưới `SCRIPT_DIR`), S5 Step 4, Rủi ro.
- **Cách gọi đã chọn:** đường dẫn tuyệt đối (không `cd` vào repo). Nhất quán trong toàn bộ mục script và S5 Step 4.
- **Spec:** không đổi (Codex Spec APPROVED). Manifest, số test, G1/G2/G3, rollback giữ như r2/r3.

## Self-review (r3, lịch sử)

- **Finding r2 → r3:** 1 → mục Disposable stack script (khung bắt buộc, thứ tự 1–6, `inv()`, `owned`); 2 → D4, S3 Interfaces `resetDatabase()`; 3 → S5 Step 4 + script bước 6.7; 4 → `SCRIPT_DIR`, artifact path, S5 Step 4, G2.
- **Spec:** không đổi so với r2 (Codex Spec APPROVED). Manifest (17 path C1), số test (+9 mặc định, 2 destructive), G1 19 / G2 37 / sau C1 20 / sau C2 18, rollback (xoá 10 + restore 7) **giữ như r2** — script vẫn ở scratchpad, ngoài manifest.

## Self-review (r2, lịch sử)

- **Spec coverage:** scheduler image `app` + `bin/scheduler.php` + 30 s + `expire-holds` + heartbeat healthcheck (S4, D5–D7); không worker/mailpit; hai test ⇒ `destructive` + DB riêng (S3, D1–D4, disposable stack); suite mặc định loại group (D3, V7); `testSchedulerExpiresHoldWithoutRequest` (S4 Step 5); full suite ×2 cùng số (V8, cộng D12/S2 cho nguồn lệch đã biết); `scheduler` healthy (V9); 7.2 (D11).
- **Finding r1 → r2:** 1 → D8, S5 Step 4, disposable script bước 4–7; 2 → D1, mục disposable script; 3 → D4, S3 Interfaces/Step 1; 4 → S1 (`ProcessRunnerTrait` + test), S3/S4 dùng trait; 5 → D12, S2, manifest; 6 → S5 Step 4 + script bước 6–7; 7 → S1 Interfaces bước 1 + `testEnvOverrideReplacesInheritedValue`; 8 → toàn file.
- **Lệch so với roadmap (cần duyệt):** DB riêng = disposable stack (D1); `phpunit.destructive.xml` (D3); scheduler verify dưới profile, acceptance chỉ trên disposable (D8); thêm `ProcessRunnerTrait` và sửa `RateLimitTest` (ngoài 2 test roadmap nêu, cần cho tính tất định); `SchedulerCliTest` không có RED riêng.
- **Số liệu:** code/config/test 16; PHP 12 (V3); hash 16 (V4); C1 17 (A10/M7); G1 19; G2 E 18 ⇒ 37; sau C1 20; sau C2 18; rollback xoá 10 + restore 7. Test mặc định: −2 (xoá skip) + 4 (`ProcessRunnerTraitTest`) + 6 (`SchedulerLoopTest`) + 1 (`SchedulerCliTest`) = **+9**; destructive: `FreshDatabaseTest` 2.
- **Điểm còn mở:** D1–D12 chờ duyệt.
