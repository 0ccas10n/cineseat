# F1c — TokenVault + log hygiene (TASKS 13.3) Implementation Plan — r5

> **Cho agent thực thi:** một batch, 4 slice TDD tuần tự (S1 → S4), rồi S5 đóng batch (verification + bàn giao). Bước dùng checkbox (`- [ ]`). Docker/DB/PHPUnit/Git mutation cần người dùng duyệt **trong lượt** (AGENTS.md 6.2). Lệnh PHP chạy trong container `app` của verify stack, kèm `-e CINEMA_VERIFY_SERVER_UUID=<uuid>` và `MSYS_NO_PATHCONV=1` khi gọi từ Git Bash. Không commit giữa các slice. Hai commit (C1 code, C2 docs đóng task) chỉ thực hiện sau khi Codex APPROVED và người dùng duyệt. Phương thức thực thi đã chốt ở roadmap: **Native**.

**Goal:**
- Có `App\Services\Crypto\TokenVault` (libsodium `crypto_secretbox`, nhiều khóa có `key_id`, khóa đầu active) để M2b/M5b dùng cho QR/view token/outbox payload.
- Thiếu/sai `CINEMA_APP_KEYS` ⇒ production trả 503 ngay khi boot; môi trường khác ghi cảnh báo.
- Access log Apache không ghi query string, Referer, User-Agent và IP đầy đủ (IPv4 hợp lệ cắt về /24; IPv6 và mọi dạng khác ghi `-`); error log (của Apache và của PHP) không chứa token/chữ ký/PII từ request hay từ exception message, không có địa chỉ client và Referer, kể cả request bị Apache từ chối và stack trace của exception.
- Có harness `LogLeakTest` chứng minh điều trên bằng sentinel, để các batch sau thêm ca thật.

**Architecture:**
- `TokenVault` là class thuần (không DB, không global): dựng từ chuỗi spec `CINEMA_APP_KEYS`, mọi lỗi ném `TokenVaultException` với lý do dựng **chỉ từ template cố định**, không chứa vật liệu khóa. Chưa wire vào `AppContext` (M2b wire).
- `public/index.php`: câu lệnh đầu tiên là `ini_set('zend.exception_ignore_args', '1')`; sau khi nạp config gọi `TokenVault::checkBoot()` trước `Request::capture()`. Wiring được chứng minh bằng child process chạy chính `public/index.php`, theo pattern `proc_open` + `PHP_BINARY` của `ExpireHoldsCliTest::runCli`, có timeout và cleanup đầy đủ.
- `App\Core\ExceptionSummary::of(Throwable): string` trả **chỉ** class, code an toàn, SQLSTATE/driver code của PDO và class của exception trước đó — không bao giờ có message. Toàn bộ **67** callsite `error_log(… . $e->getMessage())` trong `app/` + `public/` chuyển sang helper này.
- Log hygiene Apache: `LogFormat … cinema_noquery` dùng `%U` và IP đã cắt (`%{CINEMA_IP}e`: mặc định `-`, chỉ IPv4 hợp lệ được `SetEnvIf` ghi đè thành `a.b.c.0`), bỏ `%h`, `%l`, `%u`, `%r`, `%{Referer}i`, `%{User-Agent}i`; `ErrorLogFormat` bỏ `[client %a]` và phần `referer:` mặc định (D12). Image `php:apache` symlink `access.log`/`error.log` sang stdout/stderr, nên vhost có khối `<IfDefine CINEMA_LOG_CAPTURE>` ghi thêm access log và chuyển error log sang file; chỉ verify stack bật define qua `command`, conf bind-mount `:ro`.
- Error log do chính Apache sinh (request target bị từ chối) được đo bằng probe socket thô; nếu lộ sentinel thì áp D9 (redactor qua piped logger) ngay trong F1c.

**Tech Stack:** PHP 8.4.13 + Apache 2.4 mod_php, `ext-sodium`, `ext-curl` (chỉ test), PHPUnit 10.5, verify stack `compose.verify.yaml`.

**Spec:**
- `docs/plans/2026-11-04-full-project-completion-roadmap.md`: mục "F1c — TokenVault + log hygiene", Global Constraints (dòng token/log: "không log token/chữ ký/payment URL/PII nguyên vẹn"), R42, Q8.
- `docs/database-design.md`: `tickets.qr_token_hash BINARY(32)`, `qr_token_ciphertext BLOB`, `qr_key_id`; `booking_access_tokens.token_hash BINARY(32)`; `outbox_messages.payload_ciphertext BLOB`, `key_id`; đoạn "raw token không log" và "Secret mã hóa QR/outbox … tách DB … có key_id".
- TASKS 13.3: "Đổi Apache conf cần reload verify stack (duyệt riêng)".

---

## Runtime correction khi thực thi (06/11/2026, người dùng duyệt)

- **D9 regex (2 lần sửa):**
  1. `s/\?[^[:space:]\"]*/?[redacted]/g` ⇒ `s/\?[^[:space:]]*/?[redacted]/g`: bản gốc làm piped logger chết khi graceful (`/bin/sh: 1: Syntax error: Unterminated quoted string`).
  2. `s/\?[^[:space:]]*/?[redacted]/g` ⇒ **`s/[?][^[:space:]]*/?[redacted]/g`**: bản 1 vẫn chết (`/bin/sed: -e expression #1, char 30: Invalid preceding regular expression`) vì Apache **bỏ backslash** khi đọc đối số trong ngoặc kép (`\?` thành `?`). Bản cuối không còn backslash/ngoặc kép bên trong; `ApacheLogFormatTest::testLeakingLogsArePipedThroughRedactor` thêm guard "dòng ErrorLog piped không chứa backslash".
  - Đồng bộ `000-default.conf`, `ApacheLogFormatTest`, plan. **`apache2ctl -t` không khởi chạy piped logger nên không bắt được lỗi quoting/escape**; test so chuỗi cũng không. Smoke test trước reload phải chạy đúng chuỗi lệnh Apache truyền cho shell (trích từ conf trong container), không gõ lại tay. Bằng chứng runtime bắt buộc sau reload: có process `sed` trong `/proc`, log container không có lỗi shell mới, `cinema-capture-error.log` nhận dòng mới. Đánh đổi: phần redact có thể nuốt thêm `)`/`"` đứng sau query trong dòng log.
- **LogLeakTest hardening:** probe `bad percent escape` và `path above root` phải `waitForErrorLine(<marker>)`; dòng đó phải chứa `?[redacted]` và không chứa sentinel; thiếu/quá timeout ⇒ fail.
- **Reload:** `apache2ctl graceful` thay cho recreate (người dùng chọn), không đổi container ID.
- **Codex re-review R1 `710e2bf3…` (CHANGES_REQUIRED) — chỉ sửa test:**
  - `LogLeakTest`: race do ErrorLog qua piped `sed` ghi bất đồng bộ. Thêm `errorLogBarrier()`: gửi request barrier `GET /__f1c-barrier-<marker riêng>%zz?barrier=1` (Apache từ chối 400, luôn sinh đúng một dòng AH10244), chờ có hạn tới khi error log có đúng dòng chứa marker barrier và `?[redacted]`. Pipe FIFO + dòng error của request mục tiêu được ghi trước access log của nó ⇒ sau barrier, error log của request mục tiêu đã ghi xong. `assertSentinelAbsentFromLogs()` **luôn** chạy barrier trước ⇒ áp cho query, Referer, body, User-Agent và mọi probe (kể cả `expectErrorLine=false`); hai probe AH10244 vẫn giữ kiểm dòng error có marker request + `?[redacted]` + không sentinel. Không sleep cố định.
  - `FrontControllerBootTest::runFront`: cleanup fail-safe trên mọi đường thoát (`$proc = null`, `$procClosed`, `cleanupChild()` trong `finally`: đóng pipe ⇒ SIGKILL nếu còn chạy ⇒ reap có hạn `REAP_LIMIT_SEC` ⇒ `proc_close` đúng một lần khi đã thoát ⇒ xoá file tạm; lỗi cleanup ném `RuntimeException` kèm lỗi gốc làm `previous`). Seam test `afterSpawnHook` + `testRunFrontCleansUpWhenFailingAfterSpawn` (lỗi tiêm ngay sau `proc_open`: lỗi gốc giữ nguyên, `/proc/<pid>` không còn, không rò file tạm). `FrontControllerBootTest` 8 ⇒ **9** test.
  - Production/config không đổi ⇒ không graceful/recreate Apache.

## Delta r5 (sửa theo Codex re-review r4 — CHANGES_REQUIRED)

| Finding | Sửa ở đâu |
|---|---|
| 1. `ApacheLogFormatTest` cấm `%l` chung cho cả hai format ⇒ không thể xanh (`ErrorLogFormat` cần `%l` = severity) | S3 Step 1 viết lại 6 test: kiểm **riêng** đối số `LogFormat` (cấm `%h`, `%l`, `%u`, `%r`, `%q`, `%a`, `%{Referer}i`, `%{User-Agent}i`; so khớp **phân biệt hoa thường** vì `%H`/`%U` hợp lệ) và đối số `ErrorLogFormat` (cho phép `%l`; cấm `%a`, `%{c}a`, `%{Referer}i`, chuỗi `client`, `referer`). Kèm đối chiếu từng test với config S3 Step 3 để chắc cả 6 xanh. |
| 2. IPv6 /48 | Bỏ regex IPv6 và mọi tuyên bố /48. `SetEnvIf` còn **2 dòng**: mặc định `CINEMA_IP=-`, chỉ IPv4 hợp lệ ghi đè thành `/24`; IPv6/khác giữ `-`. Sửa Goal, Architecture, D12, config S3 Step 3, `testClientIpIsTruncatedBySetEnvIf`, `LogLeakTest` (vẫn chứng minh `127.0.0.1 → 127.0.0.0`), V8, Rủi ro, Chưa kiểm, Self-review. Không thêm parser/helper/dependency. |
| 3. Đường pass không marker | Xoá `markerExpected`, `assertSingleAppendedLine`, khóa `flock`/đếm dòng khỏi Interfaces và Step 7, 9, 10, 12. Mọi probe bắt buộc marker + status. Apache mất marker ⇒ dừng, ghi **unverifiable**, F1c **chưa đóng R42** cho loại request đó; chỉ một plan mới với Apache instance **thực sự cô lập** mới được đề xuất để kiểm lại — phê duyệt đơn thuần không đủ để đổi assertion. Review Focus 1, Rủi ro, Self-review cập nhật. |

Số path không đổi; số test không đổi (số tại r5, trước thực thi/fix: `ApacheLogFormatTest` 6, `LogLeakTest` 8, `FrontControllerBootTest` 8 — hiện hành xem "Self-review (hiện hành)").

## Delta r4 (sửa theo Codex re-review r3 — CHANGES_REQUIRED)

| Finding | Sửa ở đâu |
|---|---|
| 1. `runFront` timeout có thể treo ở `proc_close` | S2 Interfaces `runFront` bước 4–8 viết lại: vòng chính drain stdout/stderr + `proc_get_status` tới hạn `$timeoutSec`; quá hạn ⇒ `proc_terminate($proc, 9)` rồi **reap có hạn cứng** `REAP_LIMIT_SEC = 5` (poll `proc_get_status` mỗi 50 ms, vẫn drain pipe); **đóng toàn bộ pipe trước** `proc_close`; chỉ gọi `proc_close` khi `proc_get_status()['running'] === false`; không reap được ⇒ `fail` kèm pid/stdout/stderr/status, không gọi `proc_close`. `testRunFrontReportsTimeoutAndCleansUp` assert thời gian < `timeout + REAP_LIMIT + 1` s, `/proc/<pid>` không còn, không còn file tạm. |
| 2. Positive control probe chỉ match status | S3: mọi request (HTTP và probe thô) mang **correlation marker** ngẫu nhiên không nhạy cảm trong path `/__f1c-probe-<marker>`; `waitForMarkedLine(marker, status)` yêu cầu **một dòng** chứa cả marker và ` <status> `. Probe khai báo `markerExpected`; S3 Step 10 nếu dòng status có nhưng mất marker ⇒ dừng, báo; chỉ khi người dùng duyệt mới chuyển ca đó sang chế độ `assertSingleAppendedLine` (khóa `flock` độc quyền + đúng **1** dòng mới + 500 ms yên lặng + status khớp), ngược lại ca đó ghi **unverifiable** và F1c chưa đóng R42 cho ca đó. Không ca nào pass bằng một dòng 4xx không liên quan. |
| 3. Mâu thuẫn PII (`%h`, User-Agent) | Chốt **hướng (a)** — D12: bỏ `%h`/`%l`/`%u`/`%{User-Agent}i`, IP cắt bằng `SetEnvIf Remote_Addr` (IPv4 /24, IPv6 /48, khác ⇒ `-`), `ErrorLogFormat` không có `[client %a]`/referer. Global Constraint ghi format mới (thắt chặt so với roadmap). Test: `ApacheLogFormatTest` pin format + `SetEnvIf` + `ErrorLogFormat`; `LogLeakTest::testUserAgentSentinelNotLogged` (khớp nguyên dòng), IP field mọi dòng marker phải là `127.0.0.0` hoặc `-`, error log không chứa `127.0.0.1`. S0 Step 1 kiểm `setenvif_module`. **Không đổi path** ⇒ manifest/G2/G3/V3/V4 giữ nguyên; `LogLeakTest` 7 → 8 test. |

## Delta r3 (sửa theo Codex re-review r2 — CHANGES_REQUIRED)

| Finding | Sửa ở đâu |
|---|---|
| 1. `runFront` thiếu kiểm resource/timeout/cleanup | S2 Interfaces: hợp đồng `runFront` viết lại — assert `tempnam !== false`, `proc_open` trả resource; pipe non-blocking + `stream_select` với hạn **15 s**; quá hạn ⇒ `proc_terminate($proc, 9)`; đọc hết stdout/stderr và nội dung log **trước** cleanup; `finally` đóng mọi pipe còn mở, `proc_close`, `unlink` đúng file `tempnam` của lần gọi; mọi lỗi (timeout, exit ≠ 0, JSON hỏng) `fail` kèm exit/stdout/stderr thật. Thêm `testRunFrontReportsTimeoutAndCleansUp`. |
| 2. D8-F chưa nói rõ phải retarget test | D8-F viết lại: chọn fallback ⇒ bản plan kế tiếp phải retarget **cả** `testIgnoreArgsIsFirstStatement` và `testFrontControllerEnablesIgnoreArgs` sang HTTP qua Apache, giữ `testControlTraceContainsSentinelWithoutFrontController`, và cập nhật manifest/V3/V4/V5/số liệu **trước** khi code. |
| 3. `$e->getMessage()` không mặc nhiên an toàn | Thêm Global Constraint PII; thêm D11 + slice S4 viết lại: helper `App\Core\ExceptionSummary` + `ExceptionSummaryTest`; bảng **Callsite** liệt kê đủ 67 dòng (10 controller + `public/index.php`) được chuyển; `ErrorLogCallsiteTest` flag trực tiếp `getMessage`/`getTraceAsString`/`getTrace`/`getContext`/`__toString`/cast `(string)`/`print_r`/`var_export`/`json_encode` trong đối số `error_log` và alias đơn giản `$x = …->getMessage()`; fixture `HealthControllerTest::testDbFailureLogContainsSummaryNotMessage` với email/token sentinel trong exception message. Boot guard log bằng `TokenVaultException::safeReason()` (template cố định) thay cho `getMessage()` (D1). Manifest thêm 1 helper, 10 controller, 2 test. |
| 4. S2 RED kỳ vọng sai | S2 Step 2: đúng **2** test expected-pass (`testControlTraceContainsSentinelWithoutFrontController`, `testProductionValidKeyContinuesToRouter`), đúng **5** test expected-fail (liệt kê tên + lý do). `testRunFrontReportsTimeoutAndCleansUp` là test của chính harness, ghi riêng. |
| 5. Tính lại số liệu | Manifest (28 path, PHP 24), C1 29 path (A11/M18), G2 E 30 dòng ⇒ 49+q, G3, V3/V4/V5, Rollback (xoá 11 file mới, restore 18), Self-review. |

D1–D3, D5–D7, D9, D10 giữ nguyên ý; D1 thêm `safeReason()`. D4 giữ nguyên. D8 giữ, D8-F viết lại. D11 mới.

### Delta r2 (lịch sử, tóm tắt)
Finding r1: 1 → test invalid key spec dùng `?string $secretFragment` + message cố định; 2 → slice front controller + runner; 3 → `zend.exception_ignore_args` trong `index.php` (D8/D8-F); 4 → probe request bị Apache từ chối + D9; 5 → số liệu.

---

## Global Constraints

- Token ≥ 128 bit entropy; F1c dùng **256 bit** (32 byte) — roadmap: "32 byte = 256 bit random → base64url; hash = `sha256` 32 byte".
- Chỉ lưu hash + ciphertext có `key_id`; **không log token/chữ ký/payment URL/PII nguyên vẹn** — áp cho cả exception message (có thể chứa giá trị SQL như email trong `Duplicate entry`).
- Access log: `LogFormat "%{CINEMA_IP}e %t \"%m %U %H\" %>s %b" cinema_noquery` — **thắt chặt** so với roadmap (`%h %l %u … \"%{User-Agent}i\"`) theo D12 để không ghi IP đầy đủ/User-Agent; vẫn giữ đúng hai yêu cầu của roadmap (`%U` thay `%r`, không `%{Referer}i`).
- Error log: `ErrorLogFormat "[%t] [%-m:%l] [pid %P] %F: %E: %M"` — không có `[client %a]`, không tự nối `referer:`.
- `CINEMA_APP_KEYS` dạng `kid:base64` nhiều khóa, khóa đầu active. Thiếu key ⇒ fail-closed khi boot ở production, cảnh báo ở dev.
- Không thêm dependency Composer (Q8: `ext-sodium` sẵn trong PHP 8.4). Không migration.
- Comment tiếng Việt, tên tiếng Anh, PSR-12, `declare(strict_types=1)`.
- Không `docker compose down -v`; không chạm stack dev; không build lại image.

## Quyết định (chờ duyệt cùng plan)

| # | Quyết định | Lý do / phương án khác |
|---|---|---|
| D1 | Spec khóa: các mục cách nhau bởi `,`; mỗi mục `kid:base64` sau khi `trim`; `kid` khớp `^[A-Za-z0-9_-]{1,32}$`; base64 **chuẩn** (`base64_decode(..., true)`) phải ra đúng 32 byte; `kid` trùng ⇒ lỗi; chuỗi rỗng ⇒ lỗi. **Lý do cố định:** `CINEMA_APP_KEYS is empty`, hoặc `CINEMA_APP_KEYS entry #<n>: <type>` với `<type>` ∈ {`malformed`, `invalid key id`, `invalid base64`, `wrong key length`, `duplicate key id`}; thiếu sodium ⇒ `ext-sodium unavailable`; giải mã lỗi ⇒ `token decryption failed`. `TokenVaultException::safeReason(): string` trả đúng lý do này (cũng là message); code log dùng `safeReason()`, không dùng `getMessage()`. | Lý do dựng từ template + số thứ tự ⇒ không thể chứa kid/khóa. Getter riêng để quy tắc "không log `getMessage()`" (D11) không có ngoại lệ. |
| D2 | Ciphertext lưu dạng **binary** `nonce(24) ‖ secretbox(msg)`; `keyId` trả riêng. | Cột là `BLOB`. |
| D3 | `hash = hash('sha256', $raw, true)` trên **chuỗi base64url**; thêm `TokenVault::hashToken(string $raw): string`. | Công thức hash nằm một chỗ cho M2b/M5b. |
| D4 | `checkBoot($appEnv, $spec)` — hợp lệ ⇒ `null`; không hợp lệ và `$appEnv === 'production'` ⇒ ném `TokenVaultException`; môi trường khác ⇒ trả `CINEMA_APP_KEYS missing or invalid (<lý do D1>); token encryption unavailable`. `index.php` ghi `error_log('[boot] warning: ' . $msg)` mỗi request ở non-production. | Chấp nhận ồn log dev cho tới khi `.env` có khóa. |
| D5 | Log capture chỉ ở verify stack: `<IfDefine CINEMA_LOG_CAPTURE>` + `command: ["apache2-foreground", "-DCINEMA_LOG_CAPTURE"]` + bind-mount conf `:ro` trong `compose.verify.yaml`. | Phương án khác: `tee` ở mọi môi trường hoặc assert từ host qua `docker logs`. |
| D6 | Stack dev **không** được build lại/recreate trong F1c ⇒ dev vẫn ghi `combined` cho tới lần build sau. | Build lại image dùng chung cần duyệt riêng. |
| D7 | Không thêm `ext-sodium` vào `composer.json`. `TokenVault` kiểm `function_exists('sodium_crypto_secretbox')`. | Tránh đổi `composer.lock`. |
| D8 | `ini_set('zend.exception_ignore_args', '1');` là **câu lệnh thực thi đầu tiên** của `public/index.php` (ngay sau `declare`, trước `require` autoload). Setting là `PHP_INI_ALL`; S0 Step 2 xác minh. CLI (`bin/*`) chưa đổi — chưa có consumer token. | Image không có `php.ini` ⇒ mặc định Off, trace giữ tới 15 ký tự đầu mỗi tham số chuỗi. |
| D8-F (r3) | **Dự phòng**, chỉ khi S0 Step 2 cho thấy `ini_set` không đổi được giá trị: dùng `php_flag zend.exception_ignore_args on` trong `public/.htaccess` (mod_php, `AllowOverride All` đã có) thay cho `ini_set`. Khi chọn, **dừng và ra bản plan kế tiếp trước khi code**, trong đó bắt buộc: (a) retarget `testIgnoreArgsIsFirstStatement` **và** `testFrontControllerEnablesIgnoreArgs` sang HTTP qua Apache (setting chỉ có hiệu lực dưới mod_php, child CLI không chứng minh được); (b) giữ `testControlTraceContainsSentinelWithoutFrontController` làm đối chứng CLI; (c) thêm `public/.htaccess` (M) và cập nhật manifest, V3/V4/V5, G2/G3, rollback, số liệu. | Không code theo D8-F khi plan chưa được duyệt lại. |
| D9 | **Điều kiện, quyết định bằng quan sát S3 Step 10:** nếu probe bị Apache từ chối làm sentinel xuất hiện trong error log (hoặc access log), log tương ứng đi qua piped logger redact query: `ErrorLog "\|$exec /bin/sed -u -E 's/[?][^[:space:]]*/?[redacted]/g' >&2"` (nhánh mặc định) và `… >> ${APACHE_LOG_DIR}/cinema-capture-error.log` (nhánh capture); tương tự cho `CustomLog` nếu access log lộ. Redactor vẫn không chặn hết ⇒ dừng, báo **F1c chưa đóng được R42**, xin quyết định. | Không quan sát thấy lộ ⇒ không thêm pipe; probe ở lại làm regression. |
| D10 | Child runner `tests/Support/front_controller_runner.php` dựng `$_SERVER` tối thiểu, `ob_start()`, `require public/index.php`, rồi in JSON một dòng: `status` (`http_response_code()`), `body`, `headers` (`headers_list()`), `loaded` (`class_exists(X, false)` cho `AppContext`, `Request`, `Router`, `Database`), `ignoreArgs` (`ini_get`), `trace`. Trong CLI `headers_list()` có thể luôn rỗng ⇒ bằng chứng chính cho "không Set-Cookie" là `AppContext` **chưa load**. | Không dùng built-in server. |
| D11 (r3) | `App\Core\ExceptionSummary::of(Throwable $e): string` trả `class=<FQCN> code=<c>` [+ ` sqlstate=<S>` + ` driver=<n>` cho `PDOException`] [+ ` prev=<FQCN>` một cấp]. `code`: int ⇒ số; string khớp `^[0-9A-Z]{5}$` ⇒ giữ; khác ⇒ `?`. `sqlstate` = `errorInfo[0]` nếu khớp `^[0-9A-Z]{5}$`; `driver` = `errorInfo[1]` nếu là int. **Không bao giờ** đọc `getMessage()`, `errorInfo[2]`, trace. 67 callsite đổi `… . $e->getMessage()` / `get_class($e) . ': ' . $e->getMessage()` ⇒ `… . ExceptionSummary::of($e)`, giữ nguyên tag. | Tối thiểu, dùng chung, đủ để vận hành phân loại lỗi (class + SQLSTATE + mã driver). Mất chi tiết message trong log là chủ đích (Rủi ro). Đặt ở `app/Core` vì là tiện ích hạ tầng như `Response`. |
| D12 (r5) | **Hướng (a): không log IP đầy đủ và User-Agent.** Trong vhost, đúng 2 dòng theo thứ tự (dòng sau ghi đè dòng trước): `SetEnvIf Remote_Addr "." CINEMA_IP=-`; `SetEnvIf Remote_Addr "^(\d{1,3}\.\d{1,3}\.\d{1,3})\.\d{1,3}$" CINEMA_IP=$1.0`. IPv4 hợp lệ ⇒ `/24`; IPv6 (kể cả `::ffff:a.b.c.d`) và mọi dạng khác ⇒ `-`, không có nhánh biến đổi riêng. `LogFormat` và `ErrorLogFormat` như Global Constraints. Request bị từ chối trước giai đoạn post-read-request (chưa chạy `SetEnvIf`) cũng ghi `-`. | Phương án (b) giữ `%h`/User-Agent cần chủ dự án duyệt ngoại lệ và thu hẹp R42; không chọn. Mất IP đầy đủ/UA làm khó điều tra lạm dụng ⇒ rate limit hiện có đã dùng IP trong DB (không phải log); ghi Rủi ro. |

## Review Focus

1. **Positive control thiếu, nhầm dòng hoặc đọc log quá sớm ⇒ test xanh giả:** Apache ghi access log *sau* khi gửi response. Mỗi ca `LogLeakTest` gọi `waitForMarkedLine(marker, status)` chờ **đúng dòng** chứa correlation marker của chính request đó + status rồi mới assert vắng sentinel; không chấp nhận dòng 4xx không có marker, không có chế độ thay thế; mất marker ⇒ ca đó **unverifiable**. Error log phải có dòng `[boot] warning`.
2. **Exception message mang PII/token vào log:** PDO `Duplicate entry 'email@…'`, message exception nghiệp vụ ghép `[gốc: …]`. `ExceptionSummaryTest` + fixture `HealthControllerTest::testDbFailureLogContainsSummaryNotMessage` + `ErrorLogCallsiteTest` trên toàn `app/` + `public/`.
3. **Thông báo lỗi cấu hình làm lộ khóa:** lý do phải bằng đúng mẫu D1; cảnh báo boot/503 không chứa base64 đã đưa vào (S1, S2).
4. **Child process treo hoặc rò file tạm:** `runFront` có timeout 15 s, SIGKILL + reap có hạn, `cleanupChild()` trong `finally` cho mọi đường thoát; `testRunFrontReportsTimeoutAndCleansUp`, `testRunFrontCleansUpWhenFailingAfterSpawn`.
5. **Test HTTP/child ghi vào DB verify:** HTTP chỉ dùng path 404 `/__f1c-probe-<marker>` ngoài vùng guard, assert không `Set-Cookie`; child production dừng trước `Database`; child development/production-hợp-lệ chỉ gọi path 404.

---

## Callsite `error_log` chuyển sang `ExceptionSummary::of` (67 dòng, đọc 05/11/2026 tại `H0`)

Mỗi dòng hiện có dạng `'[tag] …: ' . $e->getMessage()`; HoldController 209 và 272 có thêm `get_class($e) . ': '` (bỏ, vì summary đã có class).

| File | Dòng | Số |
|---|---|---|
| `app/Controllers/AdminMovieController.php` | 67, 70, 97, 100, 118, 121, 152, 155, 181, 184, 227, 239 | 12 |
| `app/Controllers/AdminMoviePageController.php` | 50 | 1 |
| `app/Controllers/AdminRoomController.php` | 69, 96, 134, 152, 155, 186, 189, 232, 235, 295, 307 | 11 |
| `app/Controllers/AdminRoomPageController.php` | 53 | 1 |
| `app/Controllers/AdminShowtimeController.php` | 75, 78, 105, 108, 136, 139, 162, 165, 188, 191, 229, 232, 268, 280, 296, 308, 348, 360, 384, 395 | 20 |
| `app/Controllers/AdminShowtimePageController.php` | 68, 86 | 2 |
| `app/Controllers/HealthController.php` | 38, 44 | 2 |
| `app/Controllers/HoldController.php` | 209, 266, 272 | 3 |
| `app/Controllers/HomeController.php` | 60, 63, 98, 101, 112, 115 | 6 |
| `app/Controllers/ShowtimeController.php` | 83, 86, 97, 100, 144, 147, 158, 161 | 8 |
| `public/index.php` | 55 (`[auth] storage failure`) | 1 |
| **Tổng** | | **67** |

Ngoài `error_log`: `getMessage()` còn được ghép vào message/context của exception nghiệp vụ (`HoldException`, `CreateShowtimeException`, `CancelShowtimeException`, `PublishException`, `UpdateShowtimeException`; context `commit_error`/`rollback_error`/`original_error` trong các service). Không callsite nào ghi các giá trị đó ra log sau khi đổi; `ErrorLogCallsiteTest` flag `getMessage`/`getContext` trong đối số `error_log` để giữ như vậy. Không sửa các class này. Test hiện có chỉ assert **body** không chứa `MESSAGE_MARKER`, không assert nội dung log ⇒ không test cũ nào phụ thuộc message trong log.

---

## Manifest

| Path | Loại | Slice |
|---|---|---|
| `app/Services/Crypto/TokenVault.php` | A (prod) | S1 |
| `app/Services/Crypto/TokenVaultException.php` | A (prod) | S1 |
| `tests/Unit/Services/Crypto/TokenVaultTest.php` | A (test) | S1 |
| `config/app.php` | M (prod) | S2 |
| `public/index.php` | M (prod) | S2, S4 |
| `compose.yaml` | M (config) | S2 |
| `.env.example` | M (config) | S2 |
| `tests/Support/front_controller_runner.php` | A (test support) | S2 |
| `tests/Integration/Security/FrontControllerBootTest.php` | A (test) | S2 |
| `docker/apache/000-default.conf` | M (config) | S3 |
| `compose.verify.yaml` | M (config) | S3 |
| `tests/Unit/Security/ApacheLogFormatTest.php` | A (test) | S3 |
| `tests/Integration/Security/LogLeakTest.php` | A (test) | S3 |
| `app/Core/ExceptionSummary.php` | A (prod) | S4 |
| `tests/Unit/Core/ExceptionSummaryTest.php` | A (test) | S4 |
| `tests/Unit/Security/ErrorLogCallsiteTest.php` | A (test) | S4 |
| 10 controller trong bảng Callsite | M (prod) | S4 |
| `tests/Unit/Controllers/HealthControllerTest.php` | M (test) | S4 |
| `tests/Integration/Hold/HoldIdempotencyApiTest.php` | M (test) | S4 |
| `docs/plans/2026-11-05-f1c-log-hygiene.md` | A (plan) | — |

**Tổng:**
- **28** path code/config/test:
  - Prod mới 3: `TokenVault`, `TokenVaultException`, `ExceptionSummary`.
  - Prod sửa 12: `config/app.php`, `public/index.php`, 10 controller.
  - Config sửa 4: `compose.yaml`, `.env.example`, `000-default.conf`, `compose.verify.yaml`.
  - Test mới 7: `TokenVaultTest`, `front_controller_runner.php`, `FrontControllerBootTest`, `ApacheLogFormatTest`, `LogLeakTest`, `ExceptionSummaryTest`, `ErrorLogCallsiteTest`.
  - Test sửa 2: `HealthControllerTest`, `HoldIdempotencyApiTest`.
- PHP **24** = 3 + 12 + 7 + 2.
- C1 = **29** path: A ×11 (3 prod + 7 test + plan), M ×18 (12 prod + 4 config + 2 test).
- C2 = 2 path (`TASKS.md`, `HANDOFF.md`).
- D9 (nếu kích hoạt) chỉ sửa `000-default.conf` và `ApacheLogFormatTest.php`, đã có trong manifest. D8-F ⇒ ra bản plan kế tiếp.
- A18 và `.claude/settings.local.json` **không chạm, không stage**.

Phát sinh path ngoài manifest ⇒ dừng, báo, xin cập nhật manifest trước khi sửa.

---

## S0 — Recon read-only (cần duyệt Docker exec trong lượt)

Prefix `P = docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app`.

- [ ] **Step 1:** `P php -m` ; `P ls -l /var/log/apache2` ; `P apache2 -v` ; `P apache2ctl -M` ; `P printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` ; `P sed --version` ; `P ls /proc/self`.
  Expected: có `sodium`, `curl`; `access.log -> /dev/stdout`, `error.log -> /dev/stderr`; Apache 2.4.x; có `setenvif_module` và `log_config_module` (D12); `1` / `test` / `cinema_booking_test`; GNU sed; `/proc` có (dùng ở test timeout).
- [ ] **Step 2:** `P php -d zend.exception_ignore_args=0 -r 'var_dump(ini_set("zend.exception_ignore_args", "1"), ini_get("zend.exception_ignore_args")); function f($s){ return (new Exception())->getTraceAsString(); } echo f("f1creconsentin"), PHP_EOL;'`
  Expected: `string(1) "0"`, `string(1) "1"`, trace không có `f1creconsentin`.
  Lệch ở Step 1 ⇒ dừng, sửa D5/D7/D9. Lệch ở Step 2 ⇒ dừng, ra bản plan kế tiếp theo D8-F.

---

### S1: TokenVault

**Files:**
- Create: `app/Services/Crypto/TokenVault.php`, `app/Services/Crypto/TokenVaultException.php`
- Test: `tests/Unit/Services/Crypto/TokenVaultTest.php`

**Interfaces:**
- Produces (M2b, M5b, `OutboxWriter`; S2 dùng `checkBoot`, `safeReason`):
  - `final class TokenVaultException extends \RuntimeException` — `public function safeReason(): string` (lý do D1; constructor nhận lý do đã dựng từ template).
  - `final class TokenVault`
    - `public static function fromKeySpec(string $spec): self`
    - `public function activeKeyId(): string`
    - `public function newToken(): array{raw: string, hash: string}` — `raw` 43 ký tự base64url không padding từ `random_bytes(32)`; `hash = self::hashToken($raw)`.
    - `public static function hashToken(string $raw): string` — `hash('sha256', $raw, true)`.
    - `public function encrypt(string $plaintext): array{ciphertext: string, keyId: string}` — nonce `random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)`, ciphertext theo D2.
    - `public function decrypt(string $ciphertext, string $keyId): string` — `keyId` không có, độ dài `< NONCEBYTES + MACBYTES`, hoặc `sodium_crypto_secretbox_open` trả `false` ⇒ ném lý do `token decryption failed`.
    - `public static function checkBoot(string $appEnv, string $spec): ?string` — theo D4.

- [ ] **Step 1: Viết test `TokenVaultTest` (đỏ)** — helper `key(): string` = `base64_encode(random_bytes(32))`.
  ```php
  testRoundTripWithActiveKey()            // decrypt(encrypt('xin chào')['ciphertext'], 'k1') === 'xin chào'
  testFirstKeyIsActive()                  // spec "k2:A,k1:B" ⇒ activeKeyId() === 'k2', encrypt()['keyId'] === 'k2'
  testRotationDecryptsWithOlderKey()      // vault "k1:B" encrypt; vault "k2:A,k1:B" decrypt(…, 'k1') === plaintext
  testCiphertextDiffersEachTime()
  testTamperedCiphertextThrows()          // lật 1 byte cuối ⇒ TokenVaultException, safeReason() === 'token decryption failed'
  testUnknownKeyIdThrows()                // decrypt(…, 'nope') ⇒ cùng lý do
  testShortCiphertextThrows()             // decrypt(str_repeat("\0", 39), 'k1') ⇒ cùng lý do
  testNewTokenRawIs256BitBase64Url()      // preg_match('/^[A-Za-z0-9_-]{43}$/', raw); strlen(base64_decode(strtr(raw,'-_','+/').'=', true)) === 32
  testNewTokenHashIsSha256OfRaw()         // strlen(hash) === 32; hash === hash('sha256', raw, true) === TokenVault::hashToken(raw); !str_contains(hash, raw)
  testNewTokenIsUniquePerCall()

  /** @dataProvider invalidKeySpecs */
  testInvalidKeySpecsThrowWithoutKeyMaterial(string $spec, ?string $secretFragment, string $expectedReason)
      // try { fromKeySpec($spec); fail(); } catch (TokenVaultException $e) {
      //   assertSame($expectedReason, $e->safeReason()); assertSame($expectedReason, $e->getMessage());
      //   if ($secretFragment !== null && $secretFragment !== '') assertStringNotContainsString($secretFragment, $e->safeReason());
      // }
  invalidKeySpecs(): // [spec, secretFragment, expectedReason]
      // ''                                   , null          , 'CINEMA_APP_KEYS is empty'
      // '   '                                , null          , 'CINEMA_APP_KEYS is empty'
      // 'k1'                                 , null          , 'CINEMA_APP_KEYS entry #1: malformed'
      // 'k1:' . $b16  (base64 của 16 byte)   , $b16          , 'CINEMA_APP_KEYS entry #1: wrong key length'
      // 'k1:%%%notbase64'                    , '%%%notbase64', 'CINEMA_APP_KEYS entry #1: invalid base64'
      // 'bad kid!:' . $k                     , $k            , 'CINEMA_APP_KEYS entry #1: invalid key id'
      // str_repeat('a', 33) . ':' . $k       , $k            , 'CINEMA_APP_KEYS entry #1: invalid key id'
      // 'k1:' . $k . ',k1:' . $k2            , $k2           , 'CINEMA_APP_KEYS entry #2: duplicate key id'
      // ($k, $k2, $b16 là hằng base64 cố định trong provider static)

  testCheckBootReturnsNullWhenValid()         // checkBoot('production', 'k1:' . key()) === null
  testCheckBootProductionThrowsWhenMissing()  // checkBoot('production', '') ⇒ TokenVaultException, safeReason() 'CINEMA_APP_KEYS is empty'
  testCheckBootNonProductionReturnsWarning()  // 'development' và 'test', spec 'k1:' . $b16:
      // === 'CINEMA_APP_KEYS missing or invalid (CINEMA_APP_KEYS entry #1: wrong key length); token encryption unavailable'
  ```
- [ ] **Step 2: Chạy, xác nhận đỏ** — `P vendor/bin/phpunit tests/Unit/Services/Crypto/TokenVaultTest.php`. Expected: `Class "App\Services\Crypto\TokenVault" not found`.
- [ ] **Step 3: Viết `TokenVaultException`, `TokenVault`** theo Interfaces và D1.
- [ ] **Step 4: Chạy, xác nhận xanh** — cùng lệnh. Expected: `OK`, 0 skipped/risky.

---

### S2: Front controller — `exception_ignore_args` + boot guard

**Files:**
- Modify: `public/index.php`, `config/app.php`, `compose.yaml`, `.env.example`
- Create: `tests/Support/front_controller_runner.php`
- Test: `tests/Integration/Security/FrontControllerBootTest.php`

**Interfaces:**
- Consumes: `TokenVault::checkBoot`, `TokenVaultException::safeReason` (S1).
- Produces:
  - `config/app.php`: `'app_keys' => getenv('CINEMA_APP_KEYS') ?: ''`.
  - Runner CLI: `php -d zend.exception_ignore_args=0 tests/Support/front_controller_runner.php <mode> <requestUri> <errorLogFile> <sentinel>`; `mode` ∈ {`front`, `control`, `sleep`}.
    - `front`: `ini_set('error_log', $errorLogFile)`; `$_SERVER` = `REQUEST_METHOD=GET`, `REQUEST_URI=$requestUri`, `HTTP_HOST=localhost`, `REMOTE_ADDR=127.0.0.1`; `ob_start(); require public/index.php; $body = ob_get_clean();`.
    - `control`: bỏ qua `require`.
    - `sleep`: `sleep(30)` rồi thoát (chỉ để test timeout của harness).
    - `front`/`control` sau đó gọi `f1cTraceProbe(string $s): string` (trả `(new \Exception())->getTraceAsString()`) với `$sentinel`, rồi `echo json_encode([...D10, 'trace' => …], JSON_THROW_ON_ERROR)`.
  - `FrontControllerBootTest::runFront(string $mode, array $envOverrides, array $envRemove = [], string $uri = '/__f1c-boot-probe', int $timeoutSec = 15): array{exit: int, json: array, log: string, stdout: string, stderr: string}` — hợp đồng:
    1. `$log = tempnam(sys_get_temp_dir(), 'f1c-boot-')`; `assertNotFalse($log)`.
    2. `$env` = `getenv()` + `$envOverrides`, bỏ các khóa trong `$envRemove`.
    3. Khởi tạo `$proc = null`, `$procClosed = false`, `$primary = null`. `proc_open([PHP_BINARY, '-d', 'zend.exception_ignore_args=0', <runner>, $mode, $uri, $log, $sentinel], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes, dirname(__DIR__, 3), $env)`; `assertIsResource($proc)`; `$pid = proc_get_status($proc)['pid']`; nếu seam test `afterSpawnHook` được đặt thì gọi `($this->afterSpawnHook)($pid)` (chỉ dùng để ép lỗi ngay sau `proc_open`).
    4. **Vòng chính:** đóng stdin ngay; `stream_set_blocking(false)` cho stdout/stderr. Lặp: `drain()` (một `stream_select` 50 ms trên các pipe còn mở, `fread` 8192 byte, EOF ⇒ `fclose` pipe đó và bỏ khỏi danh sách) rồi `proc_get_status($proc)`. Lần đầu thấy `running === false` ⇒ lưu `exitcode` (giá trị này chỉ đúng ở lần đầu). Thoát vòng khi đã có `exitcode` **và** hai pipe đã EOF, hoặc khi quá `$timeoutSec` (đồng hồ `hrtime`).
    5. **Quá hạn:** `timedOut = true`; `proc_terminate($proc, 9)`; **reap có hạn cứng** `REAP_LIMIT_SEC = 5`: lặp `drain()` + `proc_get_status` tới khi `running === false` (lưu `exitcode`/`termsig`) hoặc hết hạn ⇒ `reapFailed = true`.
    6. **Đường bình thường:** `fclose` mọi pipe còn mở; chỉ khi `reapFailed === false` mới `proc_close($proc)` rồi đặt `$procClosed = true`; đọc `file_get_contents($log)`.
    7. **`catch (\Throwable $e)`:** lưu `$primary = $e` rồi ném lại (lỗi gốc giữ nguyên).
    8. **`finally` ⇒ `cleanupChild(&$pipes, $proc, &$procClosed, $pid, $log, $primary)`** — fail-safe cho **mọi** đường thoát (assert hỏng, lỗi tiêm, timeout):
       - đóng mọi pipe còn mở;
       - nếu `$proc` là resource và `!$procClosed`: `proc_get_status`; còn chạy ⇒ `proc_terminate($proc, 9)` (SIGKILL) rồi **reap có hạn** (`proc_get_status` mỗi 50 ms, tối đa `REAP_LIMIT_SEC`);
       - đã thoát ⇒ `proc_close($proc)` và `$procClosed = true` — **đúng một lần, chỉ sau khi child thoát**; vẫn chạy sau hạn ⇒ ghi lỗi cleanup, **không** gọi `proc_close`;
       - xoá file `tempnam` của lần gọi này;
       - có lỗi cleanup ⇒ ném `RuntimeException('runFront cleanup failed: …; lỗi gốc: <class>: <message>', 0, $primary)` — lỗi gốc nằm trong message **và** làm `previous`, không bị che mất.
    9. Sau `finally`, theo thứ tự: `reapFailed` ⇒ `fail("runner not reaped after SIGKILL pid={$pid}; status=<json proc_get_status>; stdout=… stderr=…")`; `timedOut` ⇒ `fail("runner timeout {$timeoutSec}s pid={$pid} termsig=…; stdout=… stderr=…")`; `exitcode !== 0` ⇒ `fail("runner exit=…; stdout=… stderr=…")`; `json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR)` lỗi ⇒ `fail("runner JSON invalid: … stdout=… stderr=…")`. Vì log đã đọc và file đã xoá trước khi decode/assert, mọi lỗi phía sau không làm rò file.
    - Thời gian tối đa của một lần gọi: `$timeoutSec + REAP_LIMIT_SEC` ở đường timeout (+ chi phí poll); đường lỗi sau `proc_open` tối đa `REAP_LIMIT_SEC`.
  - Sentinel trace 15 ký tự `'f1c' . bin2hex(random_bytes(6))` (khớp giới hạn 15 ký tự của trace).

- [ ] **Step 1: Viết runner + `FrontControllerBootTest` (đỏ).**
  ```php
  testRunFrontReportsTimeoutAndCleansUp()
      // $before = glob(sys_get_temp_dir() . '/f1c-boot-*'); $t0 = hrtime(true);
      // runFront('sleep', [], timeoutSec: 2) trong try/catch AssertionFailedError (không bắt ⇒ fail 'runFront phải báo timeout'):
      //   message bắt đầu 'runner timeout 2s pid='; parse $pid từ message
      // thời gian chạy < 2 + REAP_LIMIT_SEC + 1 = 8 s
      // !file_exists("/proc/{$pid}")  (child đã bị kill và reap, không còn zombie)
      // glob(sys_get_temp_dir() . '/f1c-boot-*') === $before  (không rò file tạm)
  testRunFrontCleansUpWhenFailingAfterSpawn()
      // afterSpawnHook = fn(int $pid) ⇒ lưu pid rồi throw RuntimeException('f1c injected failure after proc_open');
      // runFront('sleep', [], [], '/', 15) trong try/catch RuntimeException:
      //   $caught->getMessage() === 'f1c injected failure after proc_open'  (lỗi gốc giữ nguyên, không bị lỗi cleanup thay thế)
      // thời gian chạy < REAP_LIMIT_SEC + 2 s (không đợi child ngủ 30 s)
      // !file_exists("/proc/{$pid}")  (child đã bị SIGKILL và reap)
      // glob(sys_get_temp_dir() . '/f1c-boot-*') === $before  (file tạm đã xoá)
  testIgnoreArgsIsFirstStatement()
      // token_get_all(public/index.php): bỏ T_OPEN_TAG, whitespace, comment, doc comment và câu `declare(strict_types=1);`
      // chuỗi token kế tiếp ghép lại (bỏ whitespace) === "ini_set('zend.exception_ignore_args','1');"
  testControlTraceContainsSentinelWithoutFrontController()
      // mode control ⇒ json.ignoreArgs === '0'; str_contains(json.trace, $sentinel)   (đối chứng)
  testFrontControllerEnablesIgnoreArgs()
      // mode front, production + key hợp lệ ⇒ json.ignoreArgs === '1'; !str_contains(json.trace, $sentinel)
  testProductionMissingKeyReturns503BeforeAppBoot()
      // production, envRemove ['CINEMA_APP_KEYS'] ⇒ json.status === 503;
      // body chứa '<h1>503</h1>', không chứa 'CINEMA_APP_KEYS';
      // json.loaded: AppContext/Request/Router/Database đều false; không header nào bắt đầu 'Set-Cookie' (D10);
      // log chứa '[boot] app keys invalid: CINEMA_APP_KEYS is empty'
  testProductionInvalidKeyReturns503WithoutLeakingKey()
      // production, CINEMA_APP_KEYS = 'k1:' . $b16 ⇒ như trên; body, log, stdout, stderr không chứa $b16;
      // log chứa '[boot] app keys invalid: CINEMA_APP_KEYS entry #1: wrong key length'
  testProductionValidKeyContinuesToRouter()
      // production, key hợp lệ, uri '/__f1c-boot-probe' ⇒ json.status === 404; json.loaded.AppContext === true; log không chứa '[boot]'
  testNonProductionMissingKeyWarnsAndContinues()
      // development, CINEMA_APP_KEYS = 'k1:' . $b16 ⇒ json.status === 404; json.loaded.AppContext === true;
      // log chứa '[boot] warning: CINEMA_APP_KEYS missing or invalid (CINEMA_APP_KEYS entry #1: wrong key length)'; log không chứa $b16
  ```
- [ ] **Step 2: Chạy, xác nhận đỏ** — `P vendor/bin/phpunit tests/Integration/Security/FrontControllerBootTest.php`. Kỳ vọng chính xác với `index.php` hiện tại:
  - **Expected-pass (3 + 1 test harness thêm sau re-review R1 `710e2bf3…`):**
    - `testRunFrontReportsTimeoutAndCleansUp` — test của harness, không phụ thuộc `index.php`.
    - `testRunFrontCleansUpWhenFailingAfterSpawn` — test của harness, không phụ thuộc `index.php` (thêm sau khi S2 RED đã chạy; RED thực tế ghi nhận 8 test: 3 pass / 5 fail).
    - `testControlTraceContainsSentinelWithoutFrontController` — đối chứng, không `require index.php`.
    - `testProductionValidKeyContinuesToRouter` — hành vi hiện có: 404, `AppContext` load, chưa có dòng `[boot]`.
  - **Expected-fail (5):**
    - `testIgnoreArgsIsFirstStatement` — câu lệnh đầu chưa phải `ini_set`.
    - `testFrontControllerEnablesIgnoreArgs` — `ignoreArgs` `'0'`, trace chứa sentinel.
    - `testProductionMissingKeyReturns503BeforeAppBoot` — status 404, `AppContext` đã load.
    - `testProductionInvalidKeyReturns503WithoutLeakingKey` — status 404.
    - `testNonProductionMissingKeyWarnsAndContinues` — log thiếu `[boot] warning`.
  - Kết quả khác danh sách trên (thêm/bớt fail, fail vì lỗi harness) ⇒ dừng, sửa test trước khi sang Step 3.
- [ ] **Step 3: Sửa `public/index.php`.**
  - Câu lệnh đầu tiên sau `declare(strict_types=1);`: `ini_set('zend.exception_ignore_args', '1');` kèm comment tiếng Việt một dòng.
  - Sau `date_default_timezone_set(...)`, trước khối `display_errors`/`Request::capture()`: gọi `TokenVault::checkBoot((string) $appConfig['app_env'], (string) ($appConfig['app_keys'] ?? ''))`. Trả chuỗi ⇒ `error_log('[boot] warning: ' . $msg)`. Ném `TokenVaultException` ⇒ `error_log('[boot] app keys invalid: ' . $e->safeReason())`, `http_response_code(503)`, `header('Content-Type: text/html; charset=utf-8')`, echo đúng body HTML 503 đang dùng ở nhánh `PDOException`, `return;`.
  - `config/app.php` thêm `app_keys`.
- [ ] **Step 4: Chạy, xác nhận xanh** — cùng lệnh Step 2. Expected: `OK (9 tests, …)` (GREEN ban đầu trước re-review là 8 test; hiện hành 9 test, đã chạy `OK (9 tests, 67 assertions)` ×2).
- [ ] **Step 5: Config môi trường.**
  - `compose.yaml` app `environment`: `CINEMA_APP_KEYS: ${CINEMA_APP_KEYS:-}`. **Không** thêm vào `compose.verify.yaml`.
  - `.env.example`: `CINEMA_APP_KEYS=` + comment tiếng Việt: dạng `kid:base64`, nhiều khóa cách nhau bởi dấu phẩy, khóa đầu active, tạo bằng `docker compose exec app php -r 'echo "k1:".base64_encode(random_bytes(32)), PHP_EOL;'`, không commit khóa thật, bắt buộc ở production.

---

### S3: Apache log format + capture + LogLeakTest

**Files:**
- Modify: `docker/apache/000-default.conf`, `compose.verify.yaml`
- Test: `tests/Unit/Security/ApacheLogFormatTest.php`, `tests/Integration/Security/LogLeakTest.php`

**Interfaces:**
- Produces (M2b, M3a, M4a, M5b, M8a thêm ca):
  - `LogLeakTest::sendRequest(string $method, string $pathAndQuery, array $headers = [], ?string $body = null): array{status: int, headers: string}` — ext-curl tới `http://127.0.0.1`, `CURLOPT_TIMEOUT` 10 s.
  - `LogLeakTest::sendRawRequest(string $raw): string` — `fsockopen('127.0.0.1', 80, timeout 5)`, `stream_set_timeout` 5 s, ghi nguyên byte, đọc tới EOF, `fclose` trong `finally`.
  - `LogLeakTest::newMarker(): string` — `'m' . bin2hex(random_bytes(8))` (correlation marker, không nhạy cảm); path chuẩn `/__f1c-probe-<marker>`.
  - `LogLeakTest::waitForMarkedLine(string $marker, int $status, int $timeoutMs = 2000): string` — poll `usleep(50_000)` phần nối thêm từ offset `setUp` của `ACCESS_LOG` tới khi có **một dòng** chứa cả `$marker` và `"` + ` {$status} `; trả dòng đó. Dòng trả về phải khớp `^(127\.0\.0\.0|-) \[` (D12: IP đã cắt hoặc `-`). Hết hạn ⇒ `fail` kèm phần log đã đọc.
  - `LogLeakTest::waitForErrorLine(string $needle, int $timeoutMs = 2000): string` — như trên cho `ERROR_LOG`, khớp chuỗi con.
  - `LogLeakTest::errorLogBarrier(): void` — barrier cho error log (piped `sed` ghi bất đồng bộ, D9): gửi raw request `GET /__f1c-barrier-<marker riêng>%zz?barrier=1` (marker `'b' . bin2hex(random_bytes(8))`); response phải là **400** (Apache từ chối, ghi đúng một dòng **AH10244**); `waitForErrorLine("/__f1c-barrier-<marker>")` chờ có hạn (2 s, không sleep cố định); dòng đó phải chứa **marker barrier** và **`?[redacted]`**, **không** chứa query thô (`barrier=1`). Pipe FIFO + dòng error của request mục tiêu được ghi trước access log của nó ⇒ khi dòng barrier có trong file thì error log của request mục tiêu đã ghi xong. Barrier gắn với request riêng nên không thể pass nhờ một dòng lỗi không liên quan.
  - `LogLeakTest::assertSentinelAbsentFromLogs(string ...$sentinels): void` — **luôn gọi `errorLogBarrier()` trước**, rồi mới đọc phần nối thêm của **cả hai** file (access + error) và assert vắng từng sentinel. Áp cho mọi ca HTTP (query, Referer, body, User-Agent) và mọi probe (kể cả `expectErrorLine = false`).
  - Positive control của chính request mục tiêu vẫn là `waitForMarkedLine` (access log: marker + status); hai probe AH10244 (`expectErrorLine = true`) kiểm thêm `waitForErrorLine(<marker request>)`, dòng đó chứa `?[redacted]` và không chứa sentinel. Không khóa, không đếm dòng.
  - Hằng `ACCESS_LOG = '/var/log/apache2/cinema-capture-access.log'`, `ERROR_LOG = '/var/log/apache2/cinema-capture-error.log'`.

- [ ] **Step 1: Viết `ApacheLogFormatTest` (đỏ)** — đọc `000-default.conf`, bỏ dòng comment:
  ```php
  Helper private: `accessFormatArg(): string` = chuỗi trong ngoặc kép của **dòng `LogFormat` duy nhất** (assert đúng 1 dòng); `errorFormatArg(): string` = chuỗi trong ngoặc kép của **dòng `ErrorLogFormat` duy nhất** (assert đúng 1 dòng). Mọi kiểm `str_contains` dưới đây **phân biệt hoa thường**.
  ```php
  testAccessLogFormatIsExact()
      // dòng LogFormat === nguyên văn Global Constraints (… cinema_noquery)
  testAccessLogFormatHasNoSensitiveDirectives()
      // với accessFormatArg(): không chứa '%h', '%l', '%u', '%r', '%q', '%a', '%{Referer}i', '%{User-Agent}i'
      // có '%U' và '%{CINEMA_IP}e'
  testErrorLogFormatIsExactAndHasNoClientOrReferer()
      // dòng ErrorLogFormat === nguyên văn Global Constraints
      // với errorFormatArg(): không chứa '%a', '%{c}a', '%{Referer}i'; stripos 'client' === false; stripos 'referer' === false
      // ('%l' được phép: severity)
  testEveryCustomLogUsesNoQuery()
      // mọi dòng ^\s*CustomLog kết thúc bằng ' cinema_noquery'; ≥ 2 dòng; không dòng nào chứa ' combined' hoặc ' common'
  testClientIpIsTruncatedBySetEnvIf()
      // đúng 2 dòng ^\s*SetEnvIf, đúng nguyên văn và thứ tự D12, cả hai đứng trước dòng CustomLog đầu tiên;
      // không dòng SetEnvIf nào chứa ':' trong regex (không có nhánh IPv6)
  testCaptureBlockIsGuardedByDefine()
      // có '<IfDefine CINEMA_LOG_CAPTURE>' và '<IfDefine !CINEMA_LOG_CAPTURE>'; path capture chỉ nằm trong khối có define
  ```
  **Đối chiếu với config Step 3 (bảo đảm 6 test xanh được):** `accessFormatArg()` = `%{CINEMA_IP}e %t \"%m %U %H\" %>s %b` — chứa `%U`, `%H`, `%t`, `%m`, `%>s`, `%b`, `%{CINEMA_IP}e`; không có `%h`/`%u` thường (chỉ `%H`/`%U` hoa), không `%l`, `%r`, `%q`, `%a`, Referer, User-Agent. `errorFormatArg()` = `[%t] [%-m:%l] [pid %P] %F: %E: %M` — có `%l` (được phép), không `%a`, không `client`, không `referer`. CustomLog 2 dòng đều `cinema_noquery`. SetEnvIf 2 dòng không có `:`. Hai khối `IfDefine` có mặt.
- [ ] **Step 2: Chạy, xác nhận đỏ** — `P vendor/bin/phpunit tests/Unit/Security/ApacheLogFormatTest.php`. Expected: FAIL cả 6.
- [ ] **Step 3: Sửa `000-default.conf`** — thay khối `# Log`:
  ```apache
  # Không ghi query string (%U thay %r), Referer, User-Agent và IP đầy đủ: token/chữ ký/PII không được vào log (roadmap F1c, R42, D12).
  SetEnvIf Remote_Addr "." CINEMA_IP=-
  SetEnvIf Remote_Addr "^(\d{1,3}\.\d{1,3}\.\d{1,3})\.\d{1,3}$" CINEMA_IP=$1.0
  LogFormat "%{CINEMA_IP}e %t \"%m %U %H\" %>s %b" cinema_noquery
  # Bỏ [client %a] và phần "referer:" Apache tự nối vào error log.
  ErrorLogFormat "[%t] [%-m:%l] [pid %P] %F: %E: %M"
  CustomLog ${APACHE_LOG_DIR}/access.log cinema_noquery
  <IfDefine !CINEMA_LOG_CAPTURE>
      ErrorLog ${APACHE_LOG_DIR}/error.log
  </IfDefine>
  # Chỉ verify stack bật (-DCINEMA_LOG_CAPTURE) để LogLeakTest đọc được log trong container.
  <IfDefine CINEMA_LOG_CAPTURE>
      CustomLog ${APACHE_LOG_DIR}/cinema-capture-access.log cinema_noquery
      ErrorLog ${APACHE_LOG_DIR}/cinema-capture-error.log
  </IfDefine>
  ```
- [ ] **Step 4: Chạy lại, xác nhận xanh.** Expected: `OK (6 tests, …)`.
- [ ] **Step 5: Sửa `compose.verify.yaml`** — service `app`: volume `- ./docker/apache/000-default.conf:/etc/apache2/sites-available/000-default.conf:ro` và `command: ["apache2-foreground", "-DCINEMA_LOG_CAPTURE"]`, kèm comment tiếng Việt. Không thêm `CINEMA_APP_KEYS`.
- [ ] **Step 6: Recreate app verify (duyệt riêng — Docker lifecycle).**
  Run: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a up -d app` (không `--build`).
  Rồi: `P apache2ctl -t -DCINEMA_LOG_CAPTURE` ⇒ `Syntax OK`; `P apache2ctl -t` ⇒ `Syntax OK`; `P ls -l /var/log/apache2` ⇒ 2 file `cinema-capture-*.log` thường; `… ps` ⇒ `app` running, `db` healthy, `db` không bị recreate.
  App không lên ⇒ dừng, báo kèm `… logs app --tail 50`; rollback theo mục Rollback.
- [ ] **Step 7: Viết `LogLeakTest` — ca HTTP.**
  - `setUp`: `CINEMA_VERIFY_STACK !== '1'` ⇒ `markTestSkipped`; ngược lại thiếu file capture ⇒ `fail('Log capture chưa bật (-DCINEMA_LOG_CAPTURE)')`; `clearstatcache()` rồi ghi offset hai file.
  - Sentinel: `'f1c' . bin2hex(random_bytes(12))`, mỗi chỗ một giá trị; marker mỗi test một giá trị (`newMarker()`). Path probe `/__f1c-probe-<marker>` ngoài vùng guard ⇒ Router 404 cho mọi method, không session, không DB. Mọi ca HTTP: `assertStringNotContainsStringIgnoringCase('set-cookie:', $res['headers'])`; error log mới không chứa `127.0.0.1`.
  ```php
  testQueryStringSentinelsNotInAccessLog()
      // GET /__f1c-probe-<m>?token=S1&vnp_SecureHash=S2&signature=S3 ⇒ 404
      // $line = waitForMarkedLine(m, 404); $line không chứa '?'; assertSentinelAbsentFromLogs(S1, S2, S3)
  testRefererSentinelNotInLogs()
      // GET /__f1c-probe-<m>, 'Referer: https://ref.example/back?token=S4' ⇒ 404
      // waitForMarkedLine(m, 404); waitForErrorLine('[boot] warning:') (để kiểm cả phần "referer:" của error log);
      // assertSentinelAbsentFromLogs(S4); cả hai log mới không chứa 'ref.example'
  testJsonBodySentinelNotLoggedOn4xx()
      // POST /__f1c-probe-<m>, JSON {"token":"S5","signature":"S6"} ⇒ 404
      // waitForMarkedLine(m, 404); waitForErrorLine('[boot] warning:'); assertSentinelAbsentFromLogs(S5, S6)
  testUserAgentSentinelNotLoggedAndLineFormatIsExact()
      // GET /__f1c-probe-<m>, 'User-Agent: f1c-ua-S7' ⇒ 404
      // $line = waitForMarkedLine(m, 404);
      // assertMatchesRegularExpression('#^127\.0\.0\.0 \[[^\]]+\] "GET /__f1c-probe-' . m . ' HTTP/1\.1" 404 (\d+|-)$#', rtrim($line));
      // assertSentinelAbsentFromLogs(S7); access log mới không chứa '127.0.0.1'
  ```
- [ ] **Step 8: Chạy** — `P vendor/bin/phpunit tests/Integration/Security/LogLeakTest.php`. Expected: `OK (4 tests, …)`, 0 skipped.
- [ ] **Step 9: Thêm ca request bị Apache từ chối.**
  ```php
  /** @dataProvider apacheRejectedTargets */
  testApacheRejectedRequestDoesNotLeakSentinel(string $requestLineTemplate)
      // $m = newMarker(); $raw = sprintf($requestLineTemplate, $m, $S) . "\r\nHost: localhost\r\nUser-Agent: f1c-ua-$S\r\nConnection: close\r\n\r\n";
      // $resp = sendRawRequest($raw); assert preg_match('#^HTTP/1\.[01] (4\d\d) #', $resp, $st)  (Apache đã trả lời)
      // positive control BẮT BUỘC: waitForMarkedLine($m, (int) $st[1])  (một dòng chứa CẢ marker và status; không có đường thay thế)
      // assertSentinelAbsentFromLogs($S); error log mới không chứa '127.0.0.1'
  apacheRejectedTargets(): // template (%1$s = marker, %2$s = sentinel)
      // 'bad percent escape' => 'GET /__f1c-probe-%1$s%%zz?token=%2$s HTTP/1.1'
      // 'path above root'    => 'GET /../../__f1c-probe-%1$s?token=%2$s HTTP/1.1'
      // 'encoded NUL'        => 'GET /__f1c-probe-%1$s%%00?token=%2$s HTTP/1.1'
      // 'control char'       => "GET /__f1c-probe-%1\$s?token=%2\$s\x01 HTTP/1.1"
  ```
  Offset log do `setUp` ghi lại cho từng dòng provider.
- [ ] **Step 10: Quan sát** — `P vendor/bin/phpunit --filter testApacheRejectedRequestDoesNotLeakSentinel tests/Integration/Security/LogLeakTest.php`. Ghi nguyên output (status từng probe, ca nào lộ, ở log nào).
  - **Xanh cả 4** ⇒ không áp D9; ghi bằng chứng vào bàn giao; sang Step 12.
  - **Có ca đỏ vì sentinel lộ** ⇒ Step 11 (D9).
  - **Đỏ vì không tìm được dòng chứa marker** (Apache có trả 4xx nhưng dòng log mất marker, hoặc không có dòng nào) ⇒ **dừng**, báo kèm output và phần log mới. Ca đó ghi **unverifiable** trong bàn giao; F1c **chưa đóng R42** cho loại request đó. **Không** đổi assertion, không bỏ dòng provider, không thêm chế độ khóa/đếm dòng — kể cả khi có phê duyệt. Muốn kiểm loại request này sau này chỉ có thể qua **một plan mới** dựng Apache instance thực sự cô lập (không request nào khác có thể tới) và được review riêng.
  - **Đỏ vì Apache không trả 4xx** (2xx/3xx/5xx hoặc không trả lời) ⇒ dừng, báo; không sửa probe cho xanh.
- [ ] **Step 11 (chỉ khi Step 10 lộ): áp D9.**
  - Thêm vào `ApacheLogFormatTest`: `testLeakingLogsArePipedThroughRedactor()` — mỗi dòng `ErrorLog` (và `CustomLog` nếu access lộ) bắt đầu bằng `"|$exec /bin/sed -u -E 's/[?][^[:space:]]*/?[redacted]/g'`; nhánh capture ghi `>> ${APACHE_LOG_DIR}/cinema-capture-…log`, nhánh mặc định ghi `>&2` (error) hoặc stdout (access). Chạy ⇒ đỏ.
  - Sửa `000-default.conf` theo D9; `ApacheLogFormatTest` ⇒ xanh.
  - Recreate app verify như Step 6 (duyệt riêng); `apache2ctl -t` hai chế độ.
  - Chạy lại Step 10 ⇒ xanh cả 4, và Step 8 ⇒ `OK`.
  - Vẫn còn ca lộ ⇒ dừng, báo **F1c chưa đóng được R42**, kèm output và dòng log; xin quyết định.
- [ ] **Step 12: Chạy toàn file** — `P vendor/bin/phpunit tests/Integration/Security/LogLeakTest.php`. Expected: `OK (8 tests, …)` (4 HTTP + 4 probe), 0 skipped. Nếu Step 10 có ca unverifiable thì Step 12 không thể `OK`; khi đó dừng và báo người dùng. Bàn giao ghi "F1c chưa đóng R42 cho <loại request>", TASKS 13.3 không được đánh ✅; người dùng quyết định có làm tiếp S4/S5 hay không.

---

### S4: Exception summary + 67 callsite + rà `error_log`

**Files:**
- Create: `app/Core/ExceptionSummary.php`
- Modify: 10 controller trong bảng Callsite, `public/index.php` (dòng 55)
- Test: `tests/Unit/Core/ExceptionSummaryTest.php` (mới), `tests/Unit/Security/ErrorLogCallsiteTest.php` (mới), `tests/Unit/Controllers/HealthControllerTest.php` (thêm 1 test + 1 class PDO cuối file), `tests/Integration/Hold/HoldIdempotencyApiTest.php` (thêm 1 test)

**Interfaces:**
- Produces: `final class App\Core\ExceptionSummary` — `public static function of(\Throwable $e): string` (D11). Mọi batch sau log exception bằng helper này.
- Consumes: helper sẵn có của `HoldIdempotencyApiTest` (`makeFixture`, `startGuest`, `faultPdo`, `dispatchOn`, `createRequest`, `newKey`, `assertError`, hằng `CLAIM_SQL`); `HealthController`, `HealthModel`, `Database(null, $pdo)` như `HealthControllerTest`.

- [ ] **Step 1: Viết `ExceptionSummaryTest` (đỏ).**
  ```php
  testPlainExceptionHasClassAndCodeOnly()
      // of(new RuntimeException('mail a.b@example.test token f1cSENT', 42)) === 'class=RuntimeException code=42'
  testPdoExceptionKeepsSqlstateAndDriverCodeOnly()
      // $e = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x.y@example.test' for key 'uq_users_email'");
      // gán errorInfo = ['23000', 1062, "Duplicate entry 'x.y@example.test' …"] và code '23000' qua Reflection
      // === 'class=PDOException code=23000 sqlstate=23000 driver=1062'; không chứa 'x.y@example.test'
  testUnsafeStringCodeIsReplaced()
      // exception ẩn danh có protected $code = 'leak f1cSENT' ⇒ chứa 'code=?' và không chứa 'f1cSENT'
  testPreviousClassOnly()
      // of(new RuntimeException('outer f1cA', 0, new PDOException('inner f1cB'))) === 'class=RuntimeException code=0 prev=PDOException'
  testMalformedErrorInfoIsIgnored()
      // PDOException errorInfo = ['bad state!', 'x', 'secret f1cC'] ⇒ không có 'sqlstate=' và 'driver='; không chứa 'f1cC'
  ```
- [ ] **Step 2: Chạy, xác nhận đỏ** — `P vendor/bin/phpunit tests/Unit/Core/ExceptionSummaryTest.php`. Expected: `Class "App\Core\ExceptionSummary" not found`.
- [ ] **Step 3: Viết `ExceptionSummary::of`** theo D11. Chạy lại ⇒ `OK (5 tests, …)`.
- [ ] **Step 4: Viết `ErrorLogCallsiteTest` (đỏ).** Scanner `token_get_all`:
  - Tìm `T_STRING 'error_log'` theo sau `(`, gom token tới `)` cân bằng.
  - **Vi phạm** khi đối số chứa một trong:
    - `T_VARIABLE` ∈ {`$_GET`, `$_POST`, `$_SERVER`, `$_COOKIE`, `$_REQUEST`, `$_FILES`, `$request`, `$body`, `$payload`, `$headers`};
    - gọi method `getQueryParams|getPostParams|getQuery|getPost|getHeader|getCookie|getInput|getRawBody|getMessage|getTraceAsString|getTrace|getContext|__toString`;
    - cast `(string)`, hoặc hàm `print_r|var_export|json_encode|serialize`;
    - **alias đơn giản:** `T_VARIABLE` đã được gán trong cùng file bằng câu `$x = <biểu thức chứa ->getMessage(>;` (token `T_VARIABLE`, `=`, …, `getMessage`, tới `;`).
  - Hàm `findLeakyCalls(string $source): list<int>` trả số dòng của từng `error_log` vi phạm.
  ```php
  testScannerFlagsKnownLeakPatterns()
      // mỗi nguồn mẫu ⇒ [1] (hoặc dòng của error_log):
      //   'error_log("x" . $request->getRawBody());'
      //   'error_log("[t] " . $e->getMessage());'
      //   "\$m = \$e->getMessage();\nerror_log('[t] ' . \$m);"  ⇒ [2]
      //   'error_log("[t] " . (string) $e);'
      //   'error_log("[t] " . json_encode($ctx));'
  testScannerAcceptsSafePatterns()
      //   'error_log("[t] " . ExceptionSummary::of($e));' ⇒ []
      //   'error_log("[boot] warning: " . $msg);' ⇒ []   ($msg không gán từ getMessage)
      //   'error_log("[boot] app keys invalid: " . $e->safeReason());' ⇒ []
  testNoErrorLogCallLeaksInAppOrPublic()
      // quét *.php trong app/ và public/; tổng callsite > 0; vi phạm === [] (message liệt kê file:dòng)
  ```
- [ ] **Step 5: Chạy, xác nhận đỏ** — `P vendor/bin/phpunit tests/Unit/Security/ErrorLogCallsiteTest.php`. Expected: 2 test fixture xanh; `testNoErrorLogCallLeaksInAppOrPublic` FAIL liệt kê đúng **67** vị trí của bảng Callsite. Số khác 67 ⇒ dừng, đối chiếu bảng trước khi sửa.
- [ ] **Step 6: Viết fixture `HealthControllerTest::testDbFailureLogContainsSummaryNotMessage` (đỏ).**
  - Class cuối file `HealthSentinelThrowingPdo extends PDO` (DSN `sqlite::memory:`), override `query`, `prepare`, `exec` ném `PDOException("SQLSTATE[23000]: Duplicate entry 'f1c.sentinel@example.test' token=f1cHEALTHSENT")`.
  - `ini_set('error_log', $tmp)` (`$tmp = tempnam(...)`, `assertNotFalse`), khôi phục và `unlink` trong `finally`.
  - Assert: status 503; log chứa `'[health] DB failure: class=PDOException'`; log không chứa `f1c.sentinel@example.test`, `f1cHEALTHSENT`.
  - Chạy `P vendor/bin/phpunit tests/Unit/Controllers/HealthControllerTest.php` ⇒ test mới FAIL (log còn message thô), test cũ xanh.
- [ ] **Step 7: Chuyển 67 callsite** — trong từng file của bảng Callsite: thêm `use App\Core\ExceptionSummary;` (nếu chưa có), đổi `… . $e->getMessage()` ⇒ `… . ExceptionSummary::of($e)`; HoldController 209/272 bỏ `get_class($e) . ': '`. Không đổi tag, không đổi luồng xử lý.
- [ ] **Step 8: Chạy xanh** — `ErrorLogCallsiteTest` ⇒ `OK (3 tests, …)`; `HealthControllerTest` ⇒ `OK`, số test = trước + 1.
- [ ] **Step 9: Thêm `testClaimFailure503DoesNotLogRequestSecrets` vào `HoldIdempotencyApiTest`** — giống `testClaimFailureIs503WithoutBusinessWrite`; idempotency key lưu lại; `ini_set('error_log', $tmp)` (`tempnam`, `assertNotFalse`, khôi phục + `unlink` trong `finally`). Assert: 503 `service_unavailable`; log chứa `'[holds.create] unavailable: class='`; không chứa idempotency key, session secret, CSRF token.
- [ ] **Step 10: Chạy** — `P vendor/bin/phpunit tests/Integration/Hold/HoldIdempotencyApiTest.php`. Expected: `OK`, số test = trước + 1.

---

### S5: Verification + bàn giao

- [ ] **Step 1:** chạy bảng Verification (V1–V8) sau G1; dán output thật.
- [ ] **Step 2:** cập nhật `TASKS.md` (13.3 → 🔄 chờ review) và `HANDOFF.md` (file đổi, lệnh + kết quả, kết quả S3 Step 10 và D9 có áp hay không, phần chưa kiểm, SHA-256 script verify).
- [ ] **Step 3:** G2 postflight; bàn giao Codex review (R1).

---

## Git preflight / postflight / commit gate

Cùng cơ chế F1b r2/F1a r3:
- G1, G2 và phần kiểm của G3 chỉ dùng lệnh Git **chỉ đọc**. Mutation duy nhất là `git add` + `git commit` trong G3, chỉ chạy khi người dùng duyệt trong lượt đó.
- Output lưu ở scratchpad phiên: `f1c-g1-status.txt`, `f1c-g1-a18.sha`, `f1c-g2-status.txt`, `f1c-g2-a18.sha`, `f1c-R1.txt`, `f1c-R2.txt`.
- So sánh bằng `sort` + `diff` (exit 0 = khớp). **Fail-closed:** lệch ⇒ dừng, không `reset`/`restore`/unstage/xoá, báo kèm output.

**A18:** đúng 18 path, danh sách y hệt plan F1a mục "A18". Baseline blob đo 05/11/2026 trước khi tạo branch, lưu ở `C:\Users\KhangNguyen\AppData\Local\Temp\claude\cf02b15486625afd\b4ec24ca-4491-4166-a301-2ae2a9be91cc\scratchpad\f1c-a18-baseline.sha` và ghim cứng trong `f1c-git-ff-branch.sh` (SHA-256 `808be208…5d30`); G1 đo lại và phải trùng.

**SL — `.claude/settings.local.json`:** như F1b (không đọc/hash; `!!` lúc tạo branch 05/11/2026; `q = 0` nếu `!!`, `q = 1` nếu `??`).

**G1 — preflight (trước S0):**
1. `git symbolic-ref --short HEAD` = `feature/f1c-log-hygiene`.
2. `git rev-parse HEAD` = `git rev-parse main` = `913e536236c9e86e7a43f4fd4a62783b88d300fe` (`H0`).
3. `git diff --cached --quiet` exit 0.
4. SL đạt ⇒ ghi `SL_CODE`, tính `q`.
5. `git status --porcelain=v1 -uall` = S0 = A18 + `?? docs/plans/2026-11-05-f1c-log-hygiene.md` (+ `SLLINE` nếu `q = 1`), đúng **19+q** dòng.
6. `git hash-object -- <A18>` ⇒ `f1c-g1-a18.sha`.

**G2 — postflight (S5 Step 3):**
1. Branch = `feature/f1c-log-hygiene`; `HEAD` = `H0`; index rỗng.
2. `git status --porcelain=v1 -uall` = S0 ∪ E, đúng **49+q** dòng. E gồm **30** dòng:
   - ` M` ×20: `config/app.php`, `public/index.php`, 10 controller của bảng Callsite, `compose.yaml`, `.env.example`, `docker/apache/000-default.conf`, `compose.verify.yaml`, `tests/Unit/Controllers/HealthControllerTest.php`, `tests/Integration/Hold/HoldIdempotencyApiTest.php`, `TASKS.md`, `HANDOFF.md`.
   - `??` ×10: `app/Services/Crypto/TokenVault.php`, `app/Services/Crypto/TokenVaultException.php`, `app/Core/ExceptionSummary.php`, `tests/Unit/Services/Crypto/TokenVaultTest.php`, `tests/Support/front_controller_runner.php`, `tests/Integration/Security/FrontControllerBootTest.php`, `tests/Unit/Security/ApacheLogFormatTest.php`, `tests/Integration/Security/LogLeakTest.php`, `tests/Unit/Core/ExceptionSummaryTest.php`, `tests/Unit/Security/ErrorLogCallsiteTest.php`.
3. `git hash-object -- <A18>` = `f1c-g1-a18.sha`.
4. SL đạt, `SL_CODE` = G1.
5. `git diff --check` exit 0; `git hash-object -- <29 path C1>` ⇒ **R1**.

**G3 — commit gate (sau Codex APPROVED + người dùng duyệt; C1 rồi C2):** y hệt F1b G3 với:
- `M1` = 29 path (A ×11, M ×18), `R1` từ G2.5. `M2` = `TASKS.md`, `HANDOFF.md`; `R2` = hash sau khi ghi 13.3 ✅ + hash C1, đã duyệt.
- Status ghim: k=1 ⇒ tập G2.2 (**49+q**); k=2 ⇒ A18 + ` M TASKS.md` + ` M HANDOFF.md` (**20+q**).
- Hậu kiểm: sau C1 **20+q** dòng, sau C2 **18+q** dòng; A18 = G1; SL đạt.

---

## Verification (mỗi mục cần duyệt trong lượt chạy)

Prefix `P` như S0. Script verify `f1c-verify.sh` trong scratchpad, in `VERIFY PASS/FAIL`; SHA-256 ghi vào HANDOFF.

| # | Lệnh | Đạt khi |
|---|---|---|
| G1 | Git preflight (host, chỉ đọc) | đủ 6 điều kiện G1 |
| V1 | S0 Step 1–2 + `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a ps` | đúng Expected S0; stack running. `Exited` ⇒ hỏi trước khi `start`. |
| V2 | S3 Step 6 (và Step 11 nếu D9) — **duyệt riêng** | `Syntax OK` × 2; 2 file capture; `db` không recreate |
| V3 | `php -l` **24** file PHP trong manifest | `No syntax errors detected` × 24 |
| V4 | SHA-256 host = container cho **28** path code/config/test | khớp 28/28 |
| V5 | `vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete <file>`, mỗi file một process — **mới/sửa:** `TokenVaultTest`, `FrontControllerBootTest`, `ApacheLogFormatTest`, `LogLeakTest`, `ExceptionSummaryTest`, `ErrorLogCallsiteTest`, `HealthControllerTest`, `HoldIdempotencyApiTest`; **regression controller đã đổi callsite:** toàn bộ `*Test.php` trong `tests/Integration/Admin/`, `HoldApiTest`, `HomeControllerTest`, `HomeControllerIntegrationTest`, `ShowtimeControllerTest`, `ShowtimeSeatsIntegrationTest`, `AuthControllerIntegrationTest`, `RateLimitTest` | mỗi file `OK`, exit 0, 0 skipped/warning/risky/deprecation |
| V6 | `vendor/bin/phpunit --testsuite unit` | `OK`, exit 0 |
| V7 | `LogLeakTest` và `FrontControllerBootTest` lặp 2 lần | 2/2 `OK` mỗi file, cùng số test/assertion |
| V8 | `P php -r 'file_get_contents("http://127.0.0.1/health?token=f1cmanual");'` rồi `P tail -n 2 /var/log/apache2/cinema-capture-access.log` | dòng cuối bắt đầu `127.0.0.0 [` và có `GET /health HTTP/1.1"`, không có `f1cmanual`, không có `127.0.0.1` |
| G2 | Git postflight (host, chỉ đọc) | đủ 5 điều kiện G2 |

Không chạy migration (F1c không có migration). Không chạy full suite integration (F1d).

**Chưa kiểm sau batch (ghi vào bàn giao):**
- Header thật (`Content-Type`, không `Set-Cookie`) của nhánh 503 qua Apache production: chỉ chứng minh qua child CLI + `AppContext` chưa load (D10).
- Stack dev vẫn log `combined` cho tới khi build lại image (D6).
- `LogLeakTest` ca HTTP chưa từng được quan sát đỏ với format cũ; positive control thay cho bằng chứng đỏ. Ca probe Apache có quan sát thật ở S3 Step 10.
- `zend.exception_ignore_args` cho CLI `bin/*` (chưa có consumer token).
- Client IPv6 thật không có trong verify stack; theo D12 nó luôn ghi `-` (không có nhánh biến đổi), `testClientIpIsTruncatedBySetEnvIf` khóa việc không có nhánh IPv6.
- Loại request bị Apache từ chối mà mất marker trong log (nếu S3 Step 10 gặp): **unverifiable** trong F1c, R42 chưa đóng cho loại đó; chỉ kiểm lại được bằng plan mới với Apache instance cô lập.
- Message/context exception nghiệp vụ vẫn chứa `[gốc: …]`; an toàn chừng nào không bị log — `ErrorLogCallsiteTest` chỉ kiểm `app/` + `public/`, không kiểm `bin/` (`bin/*` hiện không gọi `error_log`).
- `TokenVault` dưới consumer thật (M2b/M5b); runbook xoay khóa (M8/M9).
- Full suite integration (F1d); trình duyệt thật.

---

## Ngoài phạm vi

- Wire `TokenVault` vào `AppContext`/service (M2b).
- `Referrer-Policy: no-referrer`, CSP và security header khác (M8a). Link guest `#token=` (M5b).
- Build lại image, đổi log stack dev (D6). File `php.ini` trong image.
- Sửa message/context của exception nghiệp vụ (không bị log sau F1c).
- Correlation id/`X-Request-Id`; log rotation.
- Khai báo `ext-sodium` trong `composer.json` (D7).

## Rủi ro

| Rủi ro | Giảm thiểu |
|---|---|
| Access log không còn IP đầy đủ/User-Agent ⇒ khó điều tra lạm dụng từ log | Chủ đích (D12). Rate limit dùng IP trong DB, không phụ thuộc log; IP /24 vẫn đủ phân nhóm thô. |
| `SetEnvIf` regex sai ⇒ trường IP luôn `-` hoặc lộ IP đầy đủ | `ApacheLogFormatTest` pin 2 dòng; `LogLeakTest` khớp nguyên dòng `127.0.0.0 …` (chứng minh `127.0.0.1 → 127.0.0.0`); V8 kiểm tay. |
| Client IPv6 luôn ghi `-` ⇒ không phân nhóm được IPv6 trong log | Chủ đích (D12, giải pháp nhỏ nhất); rate limit dùng IP trong DB. |
| Apache bỏ marker khỏi dòng log của request bị từ chối ⇒ không chứng minh được | Không có đường pass thay thế; ca đó unverifiable, F1c chưa đóng R42 cho loại request đó; cần plan mới với Apache cô lập. |
| Log mất chi tiết message ⇒ khó chẩn đoán sự cố | Chủ đích (Global Constraint). Summary giữ class, SQLSTATE, mã driver, class gốc; tái hiện chi tiết bằng test/verify stack. |
| Sửa 67 callsite làm đổi hành vi controller | Chỉ đổi biểu thức nối chuỗi trong `error_log`; V5 chạy regression toàn bộ test Admin/Home/Showtime/Hold/Auth. |
| Recreate app verify làm stack không lên (conf sai) | `ApacheLogFormatTest` chạy trước; V2 `apache2ctl -t`; rollback: bỏ 2 thay đổi `compose.verify.yaml`, `up -d app` lại (duyệt riêng). |
| Piped logger D9 chết ⇒ Apache mất log hoặc treo ghi | Apache tự khởi động lại piped logger; `apache2ctl -t` + chạy lại toàn `LogLeakTest`. Chỉ áp khi có bằng chứng lộ. |
| Child process treo/rò file tạm | Timeout 15 s + SIGKILL + reap có hạn; `cleanupChild()` trong `finally` (proc_close đúng một lần sau khi child thoát, xoá file tạm, lỗi cleanup kèm lỗi gốc); `testRunFrontReportsTimeoutAndCleansUp`, `testRunFrontCleansUpWhenFailingAfterSpawn`. |
| Error log qua piped `sed` ghi trễ ⇒ assert vắng sentinel đọc log quá sớm (xanh giả) | `errorLogBarrier()` luôn chạy trước `assertSentinelAbsentFromLogs()`. |
| Bind-mount conf `:ro` lệch với bản COPY trong image | Cùng một file nguồn; lệch chỉ tới lần build lại (D6). |
| Cảnh báo boot mỗi request làm ồn log dev/verify | Chủ đích (D4). |
| Child process production vô tình chạm DB | Boot guard `return` trước `AppContext`; test assert `Database` chưa load. |
| Mất khóa ⇒ không giải mã được ciphertext cũ | Chưa có dữ liệu ở F1c; runbook backup khóa ở M9. |
| Scanner bỏ sót alias phức tạp (gán qua hàm, mảng, nhiều bước) | Chấp nhận; quy ước dùng `ExceptionSummary::of`; review. |
| Stack verify không còn chạy | V1 kiểm; `Exited` ⇒ hỏi trước khi `start`. |

## Rollback

- **Chưa commit:** người dùng tự quyết `git restore -- <18 path M của C1>` và xoá **11** file mới (3 prod + 7 test/support + plan). Sau đó (duyệt riêng) `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a up -d app` để app verify quay về conf trong image. A18 và settings.local không bị ảnh hưởng. Không có migration, không có dữ liệu DB.
- **G3 dừng giữa chừng:** agent không tự unstage; người dùng quyết `git restore --staged -- <Mk>`, rồi chạy lại G3 từ bước 1.
- **Sau C1/C2:** `git revert` (C2 trước C1), cần duyệt; recreate app verify như trên.

## Commit (sau Codex APPROVED + người dùng duyệt)

- **C1 — code** (29 path):
  ```
  feat(security): add TokenVault, boot key guard and log hygiene (query/Referer/traces/exception messages)

  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  ```
- **C2 — docs đóng task:** `TASKS.md` (13.3 ✅ + hash C1), `HANDOFF.md`. Message `docs: close Task 13.3 TokenVault + log hygiene (F1c)` + dòng Co-Authored-By.
- Không push. Không merge vào `main` trong batch này.

## Self-review (hiện hành — sau thực thi và re-review, 06/11/2026)

- **Số test hiện hành (đã chạy):** `TokenVaultTest` 21; `FrontControllerBootTest` **9** (8 ban đầu + `testRunFrontCleansUpWhenFailingAfterSpawn`), `OK (9 tests, 67 assertions)` ×2; `ApacheLogFormatTest` **7** (6 + `testLeakingLogsArePipedThroughRedactor` của D9); `LogLeakTest` 8 (4 HTTP + 4 probe), `OK (8 tests, 156 assertions)` ×2; `ExceptionSummaryTest` 5; `ErrorLogCallsiteTest` 3; `HealthControllerTest` 4; `HoldIdempotencyApiTest` 17.
- **Hợp đồng harness hiện hành:** `runFront` = S2 Interfaces bước 3–9 (`$proc = null`, `$procClosed`, `cleanupChild()` trong `finally`); `LogLeakTest` = S3 Interfaces (`errorLogBarrier()` luôn chạy trước `assertSentinelAbsentFromLogs()`).
- **Số liệu path không đổi:** Manifest 28 path code/config/test, PHP 24 (V3), hash 28 (V4), C1 29 (A11/M18), C2 2, G2 E 30 ⇒ 49+q, sau C1/C2 20+q/18+q, Rollback xoá 11 + restore 18.
- Các mục Self-review/Delta bên dưới là **lịch sử**: con số trong đó là số tại thời điểm bản đó, trước khi thực thi và trước fix re-review.

## Self-review (r5, lịch sử — số trước thực thi/fix)

- **Finding r4 → r5:** 1 → S3 Step 1 (6 test tách `LogFormat`/`ErrorLogFormat`, so khớp phân biệt hoa thường, đoạn "Đối chiếu với config"); 2 → Goal, Architecture, D12, S3 Step 3 (2 dòng `SetEnvIf`), `testClientIpIsTruncatedBySetEnvIf`, V8, Rủi ro, Chưa kiểm; 3 → S3 Interfaces (bỏ `assertSingleAppendedLine`, khóa), Step 7 `setUp`, Step 9 (bỏ `markerExpected`), Step 10, Step 12, Review Focus 1, Rủi ro, Chưa kiểm.
- **Đối chiếu test với config:** 6 test `ApacheLogFormatTest` xanh được với config Step 3 (đoạn đối chiếu ở Step 1). `LogLeakTest::testUserAgentSentinelNotLoggedAndLineFormatIsExact` vẫn khớp nguyên dòng `^127\.0\.0\.0 \[…\] "GET /__f1c-probe-<m> HTTP/1\.1" 404 …` (IPv4 `127.0.0.1` → `127.0.0.0`). `waitForMarkedLine` chấp nhận IP `127.0.0.0` hoặc `-`.
- **Số liệu r5:** không thêm/bớt path ⇒ Manifest 28 path code/config/test, PHP 24 (V3), hash 28 (V4), C1 29 (A11/M18), C2 2, G2 E 30 ⇒ 49+q, G3 M1 29 / sau C1 20+q / sau C2 18+q, Rollback xoá 11 + restore 18 — **giữ như r4**. Số test: `ApacheLogFormatTest` 6, `LogLeakTest` 8 (4 HTTP + 4 probe), `FrontControllerBootTest` 8 (RED 3 pass/5 fail) — giữ như r4. Danh sách file V5 không đổi.
- **PII log:** access log không có IP đầy đủ/UA/Referer/query (IPv4 /24, khác `-`); error log không có client/referer, không exception message; trace không tham số.

## Self-review (r4, lịch sử — số trước thực thi/fix)

- **Finding r3 → r4:** 1 → S2 Interfaces `runFront` bước 4–8 + `testRunFrontReportsTimeoutAndCleansUp`; 2 → S3 Interfaces (`newMarker`, `waitForMarkedLine`, `assertSingleAppendedLine`, khóa), Step 7, Step 9, Step 10, Review Focus 1; 3 → D12, Global Constraints, Goal, Architecture, S0 Step 1, S3 Step 1/3/7, V8, Rủi ro, Chưa kiểm.
- **Lệch roadmap thêm ở r4:** `LogFormat` thắt chặt (bỏ `%h %l %u` và User-Agent, thêm IP đã cắt) và thêm `ErrorLogFormat` (D12). Hai yêu cầu gốc của roadmap (`%U`, không Referer) giữ nguyên.
- **Số liệu r4:** không thêm/bớt path ⇒ Manifest 28 path code/config/test, PHP 24 (V3), hash 28 (V4), C1 29 (A11/M18), C2 2, G2 E 30 ⇒ 49+q, sau C1/C2 20+q/18+q, Rollback xoá 11 + restore 18 — **giữ như r3**. Số test đổi: `ApacheLogFormatTest` 4 → **6**, `LogLeakTest` 7 → **8** (4 HTTP + 4 probe); `FrontControllerBootTest` giữ 8 (RED 3 pass/5 fail). Danh sách file V5 không đổi.
- **Không mâu thuẫn còn lại về PII log:** access log không có IP đầy đủ/UA/Referer/query; error log không có client/referer, không có exception message; trace không có tham số. Ngoại lệ còn lại duy nhất là IP đã cắt /24 (/48) — nằm trong D12, không phải "nguyên vẹn".

## Self-review (r3, lịch sử — số trước thực thi/fix)

- **Spec coverage:**
  - `TokenVault` libsodium + `CINEMA_APP_KEYS` nhiều khóa, khóa đầu active, `newToken/encrypt/decrypt` (S1).
  - Fail-closed production / cảnh báo dev — logic (S1) và wiring thật trong `index.php` (S2 child process).
  - `LogFormat … cinema_noquery`, bỏ `%r` và `%{Referer}i` (S3 Step 3).
  - "Không log token/chữ ký/PII nguyên vẹn": request thô (S4 scanner), exception message (S4 `ExceptionSummary` + 67 callsite + fixture sentinel email/token), stack trace (S2), Apache-generated error (S3 Step 9–11).
  - `LogLeakTest` sentinel query `token`/`vnp_SecureHash`/`signature`, `Referer`, body JSON, request bị Apache từ chối; `assertSentinelAbsentFromLogs` (S3).
  - Test roadmap: round-trip, rotation, ciphertext khác nhau, hash không chứa raw, raw 256 bit (S1); access log không chứa query/Referer, error log không chứa sentinel khi 4xx (S3) và 5xx (S4 in-process).
  - "Đổi Apache conf cần reload verify stack (duyệt riêng)" (S3 Step 6/11, V2).
- **Finding r2 → r3:** 1 → S2 Interfaces `runFront` + `testRunFrontReportsTimeoutAndCleansUp`; 2 → D8-F; 3 → Global Constraint, D1 `safeReason`, D11, bảng Callsite, S4; 4 → S2 Step 2; 5 → Manifest, G2, G3, V3/V4/V5, Rollback, bảng dưới.
- **Lệch so với roadmap (cần duyệt):** `hashToken` (D3), `checkBoot` (D4), `ini_set` trong `index.php` (D8), redactor có điều kiện (D9), `ExceptionSummary` + sửa 67 callsite (D11); ca 5xx dùng error log in-process; `compose.verify.yaml` có `command` + bind-mount (D5).
- **Rà số liệu:**

  | Hạng mục | Con số |
  |---|---|
  | Production PHP | 3 mới + 12 sửa = 15 |
  | Config không PHP | 4 sửa |
  | Test/support PHP | 7 mới + 2 sửa = 9 |
  | PHP (V3) | 15 + 9 = 24 |
  | Hash host = container (V4) | 24 PHP + 4 config = 28 |
  | C1 | 28 + plan = 29 (A11/M18) |
  | C2 | 2 |
  | G2 E | ` M` 20 (12 prod + 4 config + 2 test + TASKS + HANDOFF) + `??` 10 = 30 |
  | G2 tổng | 19 + 30 = 49+q |
  | Sau C1 / C2 | 20+q / 18+q |
  | Rollback | xoá 11 file mới; restore 18 M |
  | Callsite `error_log` đổi | 67 (66 controller + 1 `index.php`) |
  | `FrontControllerBootTest` | 8 test tại r3 (trước fix re-review): RED 3 pass / 5 fail; GREEN 8 pass — hiện hành 9 |

- **Điểm còn mở:** D1–D11 chờ duyệt; D9 quyết định bằng quan sát S3 Step 10; D8-F chỉ khi S0 Step 2 lệch.
