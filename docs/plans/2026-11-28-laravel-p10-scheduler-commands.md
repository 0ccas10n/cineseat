# P10 — Scheduler và command trên Laravel: Implementation Plan

> **Trạng thái: ĐÃ DUYỆT (28/11/2026)** — người dùng duyệt toàn bộ Q-P10-1…10 theo cột "Đề xuất" và bảng quyền một lần. Soạn tại `ce7b6da`.
> **Cho agent thực thi:** `AGENTS.md` mục 6.2, `HANDOFF.md` "Cách làm từ P5", skill `tdd`, `run-tests`, `verification-before-completion`. Steps dùng checkbox.

**Goal:** Ba job định kỳ là lệnh artisan chạy bằng `schedule:work`; hành vi thu hồi và đối soát giữ như hiện tại, trừ các điểm ở "Lệch dự kiến".

**Architecture:** Thêm ba command gọi thẳng service đã chạy trên connection Laravel (script cũ vẫn còn) → đăng ký trong `routes/console.php` → đổi compose → xóa runner cũ.

**Tech Stack:** Laravel 13.43.0 scheduler, cache lock driver `database` (`cache_locks`), coreutils `timeout` có sẵn trong image.

**Spec:** roadmap `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` mục "P10"; `TASKS.md` 14.10.

## Đã xác minh trong source (`SOURCE_INSPECTION`, tại `ce7b6da`)

| # | Nội dung |
|---|---|
| V1 | `bin/scheduler.php` chạy 3 script tuần tự mỗi 30 s, hạn 25 s/job (SIGKILL), chỉ in dòng bộ đếm và `job= exit= ms=`, ghi heartbeat dù job lỗi |
| V2 | `bin/expire-{holds,bookings}.php` (`--limit` 1..1000), `bin/reconcile-payments.php` (`--limit`, `--budget` 1..20) dùng `PdoConnection::reconnecting()`, không boot Laravel; exit 0/1/2 |
| V3 | Phần `worker` xong ở P8: `queue:work database`; số lần thử và backoff nằm trong job (`$tries = 6`, `[60, 300, 900, 3600, 14400]`). P10 không thêm `--tries`/`--backoff` |
| V4 | `routes/console.php` rỗng. `config/cinema/scheduler.php` là cấu hình runner cũ; `ConfigPathTest` đòi file này tồn tại |
| V5 | Image không có `pcntl` ⇒ framework không nhả mutex khi nhận tín hiệu. Mutex `withoutOverlapping()` mặc định **24 giờ** |
| V6 | `Schedule::command` không có hạn chạy; stdout của lệnh mặc định vào `/dev/null`; chế độ bảo trì làm job bị bỏ |
| V7 | `everyThirtySeconds` lặp bên trong một `schedule:run`; `schedule:work` mở một `schedule:run` mới mỗi phút. Chạy foreground thì mỗi job là một lần boot thêm |
| V8 | Ghi chép P8: boot Laravel CLI trên bind mount khoảng 10 s (chưa đo lại; đo ở T0) |
| V9 | Test của runner cũ: `Unit/Bin/SchedulerLoopTest` (6), `Integration/Hold/{SchedulerCliTest,ExpireHoldsCliTest}`, `Integration/Booking/ExpireBookingsCliTest`; `scheduler_fake_job.php` còn được `ProcessRunnerTraitTest` dùng |
| V10 | `config:cache` ghi `bootstrap/cache/config.php` trong bind mount chung ⇒ `app`, `scheduler`, `worker` đọc cùng một cache dù env khác nhau (P8-02) |

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Phương án khác / hệ quả |
|---|---|---|---|
| Q-P10-1 | Cách chạy job | **Foreground, tuần tự**, mỗi job một process. Trên dev Windows nhịp thực có thể chậm hơn 30 s (đúng/sai không phụ thuộc: mọi thao tác giữ ghế tự thu hồi) | `runInBackground()`: mất log bộ đếm, thêm một lần boot `schedule:finish`. `Schedule::call` trong cùng process: đúng nhịp, ít boot, nhưng không cô lập lỗi và không ép được hạn |
| Q-P10-2 | Hạn mỗi job | `Schedule::exec('timeout -s KILL 60 php artisan …')`, `withoutOverlapping(2)` (phút). Bất biến: hạn 60 s < mutex 120 s. Khác chữ roadmap (`Schedule::command`) | `Schedule::command` không hạn: job treo thì sau khi mutex hết hạn có bản chạy chồng, bản treo còn nguyên |
| Q-P10-3 | Code cũ | **Xóa ngay ở P10** `bin/{scheduler,expire-holds,expire-bookings,reconcile-payments}.php`, `PdoConnection`, khóa cũ trong config | Giữ tới P11: hai đường chạy song song, `reconnecting()` chưa xóa được |
| Q-P10-4 | Log | Giữ quy tắc cũ: chỉ chuyển ra docker log dòng bộ đếm `a=1 b=2`; trạng thái job do `schedule:run` in | In toàn bộ output của lệnh: dễ lộ thông báo lỗi |
| Q-P10-5 | Healthcheck | Một event heartbeat chạy đầu mỗi lượt, `touch` file; healthcheck `stat` ≤ 150 s, `start_period` 90 s. Đổi: DB chết ⇒ `unhealthy` (cũ vẫn `healthy`) | Ghi heartbeat theo sự kiện kết thúc từng job: kẹt mutex cũng thành `unhealthy` |
| Q-P10-6 | `config:cache` | `compose.yaml`: `APP_CONFIG_CACHE=/tmp/cinema-config.php` cho `app`, `scheduler`, `worker` ⇒ cache riêng từng container. Vẫn không chạy `config:cache`/`optimize` (`optimize` còn ghi cache route chung, chưa kiểm) | Giữ nguyên lệnh cấm, chuyển sang P11 |
| Q-P10-7 | `pcntl` | **Không thêm** (phải build lại image dùng chung). `--timeout` của worker vẫn không hiệu lực, chuyển P11 | Thêm vào Dockerfile, build lại, tạo lại container dev và verify |
| Q-P10-8 | Tham số CLI | `--limit` sai vẫn exit 2. Đổi: option lạ ⇒ exit 1 (mặc định Symfony); lặp một option thì lấy giá trị cuối | Tự phân tích argv để giữ y hệt |
| Q-P10-9 | `artisan down` | Job vẫn chạy (`evenInMaintenanceMode`) như runner cũ | Dừng job khi bảo trì: ghế và đơn không được thu hồi |
| Q-P10-10 | Review, full suite, nhánh | Một phiên, `feature/laravel-p10-scheduler` từ `main`. Codex chặn T1, T2; review toàn nhánh; full suite một lần cuối | Full suite thêm sau T4 (+ khoảng 50 phút) |

## Quyền xin duyệt một lần (cả phase P10)

Chỉ hiệu lực cho phiên này.

| Nhóm | Được tự chạy | Vẫn hỏi riêng |
|---|---|---|
| Git | `git switch -c feature/laravel-p10-scheduler main`; `git add <path>`; `git rm` đúng các file ở T4; commit plan, mỗi task **trước** review, sửa finding, docs | push, merge, reset/restore/stash/clean/rebase, xóa nhánh |
| Sửa compose | `compose.yaml`, `compose.verify.yaml` đúng nội dung T3 | `.env`, Dockerfile, service khác |
| Docker verify `cbcancelapiverify20261030a` | `ps`; `exec -T app` cho PHPUnit, `php -l`, `artisan schedule:list`/`list`; chép mã vào `/tmp` trong container để thử đột biến rồi xóa; `start`, `--profile mail start` | `up`/recreate, `down`, `down -v` |
| Docker disposable `cbp10disposable<ngày>` | Tạo từ `compose.verify.yaml` (`db app scheduler`), migrate/seed, destructive, kiểm service `scheduler` healthy và log, `down -v` **chính project đó**; UUID khác `ac980b57-…` | Project/volume khác |
| Docker dev `cinema_booking` | `ps`, `logs`, `config --hash`; `stop`/`start` `scheduler`, `worker`; **sau full suite**: `up -d --no-deps app scheduler` và `--profile dev up -d --no-deps worker`; đo `time php artisan list`; đọc `getCachedConfigPath()` trong 3 container; smoke `curl`/trình duyệt `localhost:8080`, Mailpit `8025` | `up` service khác (nhất là `db`), `down`, `down -v`, migrate có ghi |
| DB | Chỉ đọc trên verify/dev. Verify: `DELETE` theo id/key hàng thừa do test P10 (gồm `cache_locks`). Dev: scheduler tự thu hồi hàng tới hạn; smoke tạo admin thử, khách, 1 phim, 1 phòng, 1 suất publish, 2 hold (một thành đơn) + attempt fake; `UPDATE expires_at` về quá khứ cho **đúng** hold/đơn đó; rồi xóa đúng các id (kèm hàng phụ thuộc, phiên, cache, `audit_logs` của smoke), ghi danh sách vào HANDOFF. Không đụng suất thử id 5 | Mọi ghi khác |
| Codex | `codex exec -s read-only -c service_tier=default --disable fast_mode --disable ultrafast_mode -C <repo> -o <file> "<prompt>" < /dev/null` (account hai: `CODEX_HOME=$HOME/.codex-acc2`); kiểm `service_tier` trong file phiên mới nhất; nội dung repo gửi tới OpenAI, prompt cấm đọc `.env` | Quyền ghi, `--dangerously-*`, mở file đăng nhập |
| Khác | jsdom trên host; `graphify update .`; ghi plan, `TASKS.md`, `HANDOFF.md`, roadmap | Dependency, skill, hook, MCP mới; file untracked có sẵn |

## Global Constraints

- Không đổi schema, không thêm dependency. Không đụng file untracked có sẵn (kể cả file `fail()` ở gốc repo).
- Giữ dòng bộ đếm `expired_holds=<n> showtimes=<m>[ failed=<k>]`, `expired_bookings=…`, `claimed=… queried=… resolved=… deferred=… failed=…`; giữ tiền tố stderr `[expire-holds]`, `[expire-bookings]`, `[reconcile-payments]` kèm tên class lỗi, không in thông điệp lỗi.
- Mỗi suất một transaction; lỗi một suất không chặn suất khác.
- Mặc định: `--limit` 100 / 100 / 20, `--budget` 20.
- Process test chạy artisan phải qua `QueueWorkerEnvironment::with()` (kiểm danh tính DB, bỏ config cache).
- Cổng D8 trước mọi lượt PHPUnit; không chạy hai suite đè nhau; không sửa file khi suite đang chạy; số dòng 37 bảng trước bằng sau.
- Không sửa file sản phẩm để thử test đỏ: chạy trên code cũ hoặc đột biến trên bản sao.

## Review Focus

1. **Mutex kẹt:** job bị giết hoặc container bị kill giữa chừng ⇒ job chạy lại sau tối đa 2 phút, không phải 24 giờ (T2).
2. **Hai scheduler cùng lúc:** cùng một job đang chạy thì bản thứ hai bỏ qua (T2).
3. **Một suất lỗi, connection bị bỏ:** suất kế vẫn được thu hồi bằng connection nối lại (T1).
4. **Log:** output lạ hoặc thông điệp lỗi của job không ra docker log (T2).
5. **Healthy giả:** `schedule:work` đứng hoặc không chạm DB được ⇒ `unhealthy` trong khoảng 150 s (T2, T3).

## Tasks

Mỗi task: RED → code → GREEN theo nhóm liên quan → commit → Codex review (task chặn phải `APPROVED` mới đi tiếp).

### - [ ] T0 — Precheck

Tạo nhánh, commit plan. Verify: UUID `ac980b57-…`, D8, 37 bảng, `cache_locks`/`jobs`/`failed_jobs` rỗng. Dev: dừng `scheduler`, `worker`; đo `time php artisan list` và `time php bin/reconcile-payments.php --help` (lệnh sau thoát 2 trước khi mở DB).
**Cổng:** boot artisan trên dev quá 30 s ⇒ dừng, hỏi lại Q-P10-1/2.

### - [ ] T1 — Ba command (chặn)

**Files:** Create `app/Console/Commands/{ExpireHolds,ExpireBookings,ReconcilePayments}.php`, `tests/Feature/Console/ExpiryCommandRecoveryTest.php`. Modify `tests/Integration/Hold/ExpireHoldsCliTest.php`, `tests/Integration/Booking/ExpireBookingsCliTest.php`.

**Interfaces — Produces:**
- `cinema:expire-holds {--limit=100}`, `cinema:expire-bookings {--limit=100}`, `cinema:reconcile-payments {--limit=20} {--budget=20}`; exit 0 ổn, 1 lỗi DB/cấu hình, 2 giá trị tham số sai.
- Service dựng bên trong `try` của `handle()` (connection: `DB::connection()`; registry, vault lấy từ container).

- [ ] Port hai CLI test sang `php artisan cinema:…`, giữ assertion (đổi `unknown option` theo Q-P10-8). Thêm:
  - `testReconcileCommandRejectsArgumentsBeforeOpeningDatabase`: `--limit=21`, `CINEMA_DB_HOST=invalid.invalid` ⇒ exit 2;
  - `test_failed_showtime_does_not_stop_next_showtime`: hai suất có hold tới hạn, tiêm lỗi commit ở suất đầu ⇒ suất hai `expired`, dòng `failed=1`, exit 1;
  - `test_command_error_prints_class_only`: lỗi cấu hình khóa ⇒ stderr có tên class, không có giá trị khóa.
- [ ] RED (lệnh chưa tồn tại) → viết command → GREEN `tests/Integration/{Hold,Booking}`, `tests/Feature/Console` → commit `feat(console): expiry and reconcile commands`.

### - [ ] T2 — Đăng ký lịch (chặn)

**Files:** Create `app/Console/ScheduleOutput.php`, `tests/Unit/Console/ScheduleOutputTest.php`, `tests/Feature/Console/{ScheduleRegistrationTest,SchedulerOverlapTest}.php`, `tests/Support/schedule_tick.php`. Modify `routes/console.php`, `config/cinema/scheduler.php` (thêm khóa mới, chưa xóa khóa cũ), `tests/Integration/Hold/SchedulerCliTest.php`.

**Interfaces — Produces:**
- Config: `command_timeout_seconds` (env `CINEMA_SCHEDULER_COMMAND_TIMEOUT`, mặc định 60, ngoài 1..110 ⇒ ném lỗi), `overlap_expires_minutes` = 2, `heartbeat` (env `CINEMA_SCHEDULER_HEARTBEAT`, rỗng ⇒ không ghi).
- `ScheduleOutput::counters(string $output): string` giữ đúng các dòng khớp `/\A[a-z_]+=\d+( [a-z_]+=\d+)*\z/`.
- Thứ tự event: heartbeat, expire-holds, expire-bookings, reconcile-payments; tất cả `everyThirtySeconds()`, `evenInMaintenanceMode()`; ba job thêm `withoutOverlapping(2)`, `sendOutputTo(<file trong /tmp riêng từng job>)`, `thenWithOutput(...)`.
- `php tests/Support/schedule_tick.php [--only=<tên lệnh>]`: một lượt qua `Schedule`, in `ran <lệnh> exit=<n>` hoặc `skipped <lệnh>`, thay cho `--once`.

- [ ] Test:
  - `test_registers_four_events_every_thirty_seconds` (repeat 30, chạy khi bảo trì; ba job: hạn 60, mutex 2 phút, hạn < mutex × 60);
  - `test_scheduler_no_overlap_two_instances`: khóa hàng suất từ connection khác; process A chạy `expire-holds` và đứng ở khóa; process B ⇒ `skipped`, không có bộ đếm; nhả khóa ⇒ A in `expired_holds=1 showtimes=1`; `cache_locks` về như trước;
  - `test_command_over_timeout_is_killed_and_lock_released`: hạn 20 s, giữ khóa lâu hơn ⇒ exit 137, hold còn `active`, `cache_locks` rỗng, lượt sau thu hồi được;
  - `test_expired_lock_is_taken_over`: hàng `cache_locks` đã hết hạn không chặn job;
  - `test_failing_job_is_reported_and_others_run`: khóa TokenVault sai ⇒ reconcile exit 1, hai expiry exit 0;
  - `ScheduleOutputTest`: dòng chứa token giả bị loại, dòng bộ đếm giữ nguyên;
  - `test_heartbeat_touched_when_configured`;
  - `test_unreachable_database_leaves_heartbeat_untouched`: `schedule:run` thật với `CINEMA_DB_HOST=invalid.invalid` (truyền env trực tiếp, không chạm được DB nào) ⇒ heartbeat không được ghi;
  - `SchedulerCliTest` port (giữ assertion trạng thái DB và bộ đếm, thay heartbeat JSON bằng mã thoát của tick), cộng một ca chạy thật `php artisan schedule:run` thấy bộ đếm trên stdout. Giữ chốt fail-closed "không có candidate ngoài fixture"; chạy với `APP_KEY` rỗng.
- [ ] RED → code → GREEN `tests/Feature/Console`, `tests/Unit`, `SchedulerCliTest` → commit `feat(console): schedule expiry and reconcile jobs`.

### - [ ] T3 — Compose (không chặn)

**Files:** Modify `compose.yaml`, `compose.verify.yaml`. Create `tests/Feature/Console/SchedulerComposeTest.php`.

- `scheduler` (cả hai file): `command: ["php", "artisan", "schedule:work"]`; env `CINEMA_SCHEDULER_HEARTBEAT=/tmp/cinema-scheduler.heartbeat`; healthcheck `CMD-SHELL` cùng dạng `worker`, ngưỡng 150; `start_period: 90s`.
- `compose.yaml`: `scheduler` thêm `APP_KEY: ${APP_KEY:-}`; `APP_CONFIG_CACHE` theo Q-P10-6; sửa comment đầu file. `compose.verify.yaml` không đặt `APP_CONFIG_CACHE` và vẫn không publish cổng.
- [ ] Test: chạy chính lệnh healthcheck lấy từ compose với file thiếu / cũ 151 s / mới 100 s (mẫu `QueueWorkerCliTest`); ba service dev có `APP_CONFIG_CACHE`.
- [ ] GREEN → disposable riêng cho T3: migrate, bật `scheduler`, đợi `healthy`, đọc log thấy bộ đếm mỗi phút, gỡ disposable (destructive ở T5 dùng disposable mới, không bật `scheduler`) → commit `build(compose): run scheduler with schedule:work`.

### - [ ] T4 — Xóa runner cũ (không chặn)

**Files:** Delete `bin/{scheduler,expire-holds,expire-bookings,reconcile-payments}.php`, `app/Database/PdoConnection.php`, `tests/Unit/Bin/SchedulerLoopTest.php`. Modify `config/cinema/scheduler.php` (bỏ `interval_seconds`, `job_timeout_seconds`, `jobs`), `app/Services/Payment/BookingMailQueue.php` (comment). Giữ `tests/Support/scheduler_fake_job.php`.

| Ca cũ (`SchedulerLoopTest`) | Thay bằng |
|---|---|
| Chạy mọi job, ghi heartbeat | Đăng ký 4 event, heartbeat, `schedule:run` thật |
| Job lỗi không chặn job sau | `test_failing_job_is_reported_and_others_run` |
| Job treo bị kill | `test_command_over_timeout_is_killed_and_lock_released` |
| Chỉ chuyển dòng bộ đếm | `ScheduleOutputTest` |
| `--health` mới/cũ/thiếu | `SchedulerComposeTest` (bỏ ca "JSON hỏng": heartbeat không còn là JSON) |
| Tham số, config sai ⇒ 2 | Ca tham số của command; ca timeout ngoài khoảng (bỏ `--config`) |

- [ ] `grep -rnE "PdoConnection|bin/(scheduler|expire-|reconcile)" app bin config routes tests compose*.yaml` rỗng → GREEN `tests/Unit` và các nhóm trên → commit `refactor(console): remove legacy scheduler scripts`.

### - [ ] T5 — Đóng phase

Codex review `main..HEAD` → sửa (skill `receiving-code-review`) → full suite: unit, feature, integration, destructive (disposable), jsdom; dán output, ghi chênh lệch so baseline → gỡ disposable → dev: so `config --hash`, `up -d --no-deps` theo bảng quyền, `scheduler`/`worker` healthy, log có bộ đếm, hold và đơn smoke quá hạn tự thu hồi không cần request → xóa dữ liệu smoke → `graphify update .` → "Kết quả thực thi", `HANDOFF.md`, `TASKS.md` (14.10), roadmap, `README.md` nếu cần → commit docs. Merge `main`, push: chỉ khi người dùng duyệt.

## Test theo tầng

| Tầng | Khi nào | Baseline P9 (`162707f`) |
|---|---|---|
| Nhóm liên quan | Sau mỗi task | — |
| unit / feature | Cuối phase | 495/1203 · 807/11668 |
| integration (33–38 phút) | Cuối phase | 1563/32947 |
| destructive (khoảng 11 phút) | Cuối phase, disposable | 17/2388 |
| jsdom | Cuối phase | 9/9 |

## Lệch dự kiến và rủi ro

- Nhịp thực trên dev phụ thuộc thời gian boot; một lượt dài hơn một phút thì hai `schedule:run` đan nhau, mutex chặn trùng job.
- Hạn mỗi job 25 s → 60 s.
- Vòng lặp lặp-trong-phút của framework đọc bảng `cache` khoảng 10 lần/giây khi rảnh.
- Container bị kill giữa job: job đó nghỉ tối đa 2 phút. `docker stop` vẫn chờ hết 10 s như hiện nay.
- DB mất kết nối: `schedule:run` in lỗi của framework (SQL bảng `cache`, host, user DB) ra docker log; runner cũ không in.
- `schedule:run` thật trong test kéo dài tới hết phút.

## Không làm

Xóa `app/Core`, `app/Legacy`, `bin/{migrate,seed}.php`, `bin/lib` (P11); `pcntl`; chạy `config:cache`/`optimize`; sửa lỗi đếm giờ `checkout.js`.

## r2 — Bổ sung sau Codex đầu phase (28/11/2026)

Nguồn: `storage/logs/codex-p10-invariants.md` (gitignore; `service_tier` default, chỉ đọc, 5h 9%, tuần 40%). Mục r2 **thắng** phần trên khi khác nhau. T0: verify UUID `ac980b57-…`, D8, 37 bảng, `jobs`/`failed_jobs`/`cache_locks` rỗng; dev đã dừng `scheduler`, `worker`; boot `artisan list` trên dev 11,8–13,0 s (cổng 30 s đạt).

**Nhận, làm thêm**
- Tên mutex cố định `cinema-schedule:<lệnh>` (đổi hạn không tách khóa).
- Process test từ chối ghi đè `CINEMA_DB_*`/`APP_CONFIG_CACHE`; ca không có DB đi đường riêng với host không tồn tại. Chốt "không có candidate ngoài fixture" cho mọi ca T1, T2 mới có thể ghi.
- Thêm ca: recovery cho booking, số 0 đứng đầu, biên trên của tham số; ca timeout chạy cả lượt (job đầu bị giết, job sau vẫn chạy) và kiểm process con đã biến mất.

**Chấp nhận, ghi rõ (không đổi thiết kế đã duyệt)**
1. Chỉ tuần tự trong một `schedule:run`: lượt dài hơn một phút thì job **khác loại** có thể chạy đan nhau (runner cũ không bao giờ). Mỗi job vốn an toàn khi chạy cùng request web nên không giữ khóa cho cả lượt.
2. Framework nhả mutex bằng `forceRelease()`: nếu process lịch đứng quá 120 s (máy ngủ) rồi chạy tiếp, nó có thể xóa khóa của lượt mới và cho thêm một bản chạy chồng. Hậu quả giới hạn ở chạy trùng, vốn an toàn nhờ khóa hàng và claim.
3. 120 s là tuổi khóa; job chạy lại ở lượt kế sau đó.
4. 150 s là tuổi file heartbeat; Docker báo `unhealthy` muộn hơn (`interval` 30 s × `retries` 3). Heartbeat đầu lượt chỉ chứng minh lịch còn chạy và đọc được bảng `cache`, không chứng minh job thành công (như runner cũ).
5. `sendOutputTo` gộp stderr vào file; bộ lọc chỉ cho qua dòng `chữ=số` nên không mang được dữ liệu. Lỗi ngoài job (cache/DB) do framework in, đã ghi ở "Lệch dự kiến".
6. `compose.verify.yaml` giữ không đặt `APP_CONFIG_CACHE`; `scheduler` verify chỉ bật trên disposable.
7. `--limit=0 --limit=1` lấy giá trị cuối (Q-P10-8).

**Sau review T2**
- Hạn job chỉ nhận **1..60 s** (thay "1..110"): mutex 120 s tính từ trước câu INSERT, câu đó có thể chờ khóa 50 s. Config giữ chuỗi thô, `ScheduleSettings::commandTimeout()` kiểm lúc đăng ký lịch.
- Không đổi: file output của job ở `/tmp` tên cố định, quyền mặc định. Container `scheduler` chỉ có một người dùng, nội dung chỉ gồm ID suất và tên class.
- Chấp nhận, không đổi mutex 2 phút đã duyệt: trần 60 s chỉ chừa **một** lần chờ khóa. Hai lần chờ liên tiếp trên `cache_locks` (câu ghi mutex rồi câu dọn khóa hết hạn chạy ngẫu nhiên 2%), tổng trên 60 s, có thể cho job sống lâu hơn mutex và bị chạy trùng. Chỉ `scheduler` ghi bảng này, và chạy trùng an toàn (cùng hậu quả với mục r2.2).

**Sau review toàn nhánh**
- Bộ đếm: `schedule:work` cắt `\n` ở đầu mỗi đoạn output chuyển tiếp, nên đoạn ghi bắt đầu bằng dấu cách rồi mới xuống dòng (`ScheduleOutput::logChunk()`).
- Triển khai: README ghi quy trình dừng `scheduler` trước khi lấy code mới và tạo lại container.
- Không đổi: `APP_CONFIG_CACHE` ở `/tmp` của container. Đây là stack dev; mã nguồn bind mount (gồm `artisan`, `bootstrap/`) mà `app` thấy đã ghi được nên đường dẫn này không mở thêm quyền (kiểm quyền file ở smoke dev). Môi trường triển khai thật phải chọn đường dẫn người dùng web không ghi được.

## Kết quả thực thi (28/11/2026)

T0–T5 xong trên `feature/laravel-p10-scheduler` (từ `main` = `ce7b6da`, code đến `a5da5e4` + docs), đã fast-forward vào `main` theo yêu cầu người dùng ngày 28/11, chưa push.

### Commit

| Task | Commit |
|---|---|
| T0 | `4a72cdc` plan · `512f650` ghi review đầu phase |
| T1 | `091e3f1` command · `f4310c8`, `2cd3f87` sửa review |
| T2 | `8d3578e` lịch · `cd6c178`, `fff4e02` sửa review |
| T3 | `1bcf13a` bộ đếm riêng dòng · `66a8ba3` compose |
| T4 | `022c99b` xóa runner cũ |
| T5 | `a5da5e4` sửa review toàn nhánh · docs |

### Review (Codex chỉ đọc, `service_tier` default)

T1: 2 lượt `CHANGES_REQUESTED` rồi `APPROVED`. T2: 2 lượt `CHANGES_REQUESTED` rồi `APPROVED`. Toàn nhánh: 1 lượt `CHANGES_REQUESTED` rồi `APPROVED` tại `a5da5e4`. Quota cuối: 5h 84%, tuần 52%. Finding không sửa, lý do ở các mục trên: đối số lạ in ra stderr, hai lần chờ khóa trên `cache_locks`, file output ở `/tmp`, `APP_CONFIG_CACHE` ở `/tmp`.

### Test cuối phase (tại `a5da5e4`, stack verify, số dòng 37 bảng trước = sau)

| Suite | Kết quả | Baseline P9 | Chênh lệch |
|---|---|---|---|
| unit | 502 / 1129 | 495 / 1203 | −6 `SchedulerLoopTest`, +3 `ScheduleOutputTest`, +10 `ScheduleSettingsTest` |
| feature | 830 / 12162 | 807 / 11668 | +23 `tests/Feature/Console` (recovery 10, lịch 1, overlap 6, compose 6) |
| integration (38 phút) | 1564 / 33031 | 1563 / 32947 | `ExpireHoldsCliTest` 6→7, `ExpireBookingsCliTest` 5→6, `SchedulerCliTest` 5→4 |
| destructive (disposable `cbp10disposable20261128b`, đã `down -v`) | 17 / 2388 | 17 / 2388 | không |
| jsdom | 9/9 | 9/9 | không |

T3: disposable `cbp10disposable20261128a` (đã `down -v`), `scheduler` mới `healthy`, in bộ đếm; khóa thử cấp cho `scheduler` bằng file override ngoài repo.

Chuyển ca: `testReconcileCliRejectsArgumentsBeforeOpeningDatabase` sang `ExpiryCommandRecoveryTest`; `testSchedulerRunsReconcilePaymentsAndReportsThreeJobs` được thay bằng ca `schedule:run` thật; ca `SchedulerLoopTest` theo bảng ở T4; ca "option lạ" tách riêng vì exit 1 (Q-P10-8).

### Lệch và giới hạn đã ghi

1. Hạn mỗi job chỉ nhận 1..60 s (plan gốc ghi 1..110).
2. Job khác loại có thể chạy đan nhau khi một lượt dài hơn một phút.
3. Trên dev, boot artisan 11–13 s: heartbeat cách nhau khoảng 20–40 s, mỗi job chạy lại sau khoảng 40–60 s (không đúng 30 s).
4. `docker stop` kill scheduler (không có `pcntl`); mutex của job đang chạy còn lại, job đó nghỉ tối đa 2 phút (đã thấy ở smoke).
5. Vòng lặp trong phút của framework đọc bảng `cache` liên tục khi rảnh (chưa đo tải).
6. DB mất: framework in lỗi (SQL bảng `cache`, host) ra docker log.
7. `compose.verify.yaml` không cấp `CINEMA_APP_KEYS` cho `scheduler` (như trước P10): bật profile `scheduler` mà không override thì job đối soát lỗi.
8. `config:cache` đã tách đường dẫn theo container dev; vẫn chưa chạy `config:cache`/`optimize` (`optimize` còn ghi cache route chung, chưa kiểm).
9. `--timeout` của worker vẫn không hiệu lực (không `pcntl`).
10. Ngoài bảng quyền: đã chạy `composer dump-autoload` trong container verify sau khi xóa file (chỉ sinh lại autoload trong `vendor/`).
11. Một file rỗng `getMessage()` + backtick xuất hiện ở gốc repo trong lượt Codex review T1 (đã xóa); file rỗng cũ `fail()` + backtick còn nguyên.

### Smoke dev `localhost:8080`

- Áp compose: `up -d --no-deps app scheduler` và `--profile dev up -d --no-deps worker`; `db`, `mailpit` không bị tạo lại. Ba container dùng `/tmp/cinema-config.php`, chưa có cache. Mã nguồn bind mount hiện `rwxrwxrwx` trong container.
- Admin tạm, phim, phòng 2×3, suất publish; hold A (chỉ giữ) và hold B → đơn → 1 attempt fake. Cho hold A và đơn quá hạn lúc 12:07:40 UTC, không gửi request nào nữa: hold A `expired` sau 22 s, đơn `expired` sau 59 s, ghế về `available`, attempt `expired` và được đối soát (`claimed=1 … deferred=1`). Dòng bộ đếm đứng riêng. `scheduler`, `worker` `healthy`, `/health` 200.
- Đã xóa: user 18 (2 `user_roles`, `user_sessions` 46–48), phim 8, phòng 6 (ghế 109–114), suất 11 (6 `showtime_seats`), hold 25–26, đơn 17 (`booking_items` 25), `payment_transactions` 15, `payment_notifications` 26, `idempotency_keys` 39–40, 3 `sessions`, 16 key `cache`. Số dòng mọi bảng khớp trước smoke (trừ `cache_locks`, đổi theo job đang chạy). Suất thử id 5 còn `open`.
- Không kiểm trên trình duyệt (P10 không đổi giao diện).
