# P3 — Eloquent models và enum trạng thái — Implementation Plan

> **Cho agent thực thi:** AGENTS.md mục 6.2 (Claude Code/Sol writer, Codex review read-only). Nhánh `feature/laravel-p3-models` tách từ `main` = `3f0c593`. Mọi lệnh Docker/Composer/PHPUnit/DB/Git cần người dùng duyệt **trong lượt**. Steps dùng checkbox (`- [ ]`).
> **Trạng thái: r6 (25/11/2026), ĐÃ DUYỆT.** Người dùng duyệt Q-P3-1…Q-P3-8 theo cột "Đề xuất" (25/11/2026), chọn **subagent-driven**: mỗi task T1–T3 do một phiên Codex writer làm theo prompt Opus soạn, một phiên Codex **khác** review read-only rồi mới sang task kế; T0 và T4 do Opus chạy; cuối batch review toàn nhánh. Lệnh runtime/Git vẫn duyệt trong lượt. Nhánh `feature/laravel-p3-models` đã tạo từ `3f0c593`. Re-review r5 kết luận `APPROVED_WITH_NOTES` (đề xuất duyệt Q-P3-1…Q-P3-8). r6 sửa finding P2 về danh tính disposable (Task 4 Step 1b) và chuyển các ghi chú còn lại vào "Ghi chú cho review Task 2".

**Goal:** Có lớp Eloquent model cho toàn bộ bảng nghiệp vụ còn dùng, đọc/ghi `DATETIME(6)` đúng UTC và đủ microsecond, enum trạng thái khớp `CHECK` của schema. Code cũ vẫn chạy y nguyên trên model PDO (chuyển sang `App\Legacy\Models`).

**Architecture:**
- Task 1 là refactor thuần: 24 model PDO trong `app/Models/` chuyển sang `app/Legacy/Models/` (namespace `App\Legacy\Models`), sửa mọi caller. Không đổi hành vi. Làm trước để `app/Models/` trống: caller nào bị sót sẽ lỗi "class not found" ngay, thay vì âm thầm trỏ vào model Eloquent cùng tên ở Task 3.
- Task 2 dựng nền: base `App\Models\Model` (UTC + microsecond), connection MySQL ép binding thời gian về UTC + microsecond, 6 enum.
- Task 3 viết 25 model + quan hệ + cast. Độ phủ được kiểm bằng test **đọc schema** (FK, kiểu cột, CHECK, cột generated), không liệt kê tay từng model, nên không thể thiếu một cột hay một FK mà test vẫn xanh. Ngoại lệ có chủ đích duy nhất: `fk_booking_items_showtime_seat` (FK kép không trỏ vào `id`, không có quan hệ).
- Model mới chưa có caller trong app. Service/controller chuyển sang dùng chúng ở P4–P9.

**Tech Stack:** Laravel 13.43.0, Eloquent, MySQL 8.4.11, PHPUnit 10.5, PHP 8.4.13.

**Spec:** `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` (mục P3, Global Constraints, Review Focus 2, E10); `database/schema/mysql-schema.sql` (nguồn của FK/CHECK/kiểu cột); `TASKS.md` 14.3.

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Hệ quả |
|---|---|---|---|
| Q-P3-1 | Roadmap ghi "29 model". Schema có 29 bảng nghiệp vụ, trong đó 2 là pivot (`movie_genres`, `user_roles`, PK kép, không `updated_at`) và 2 bảng sẽ ngừng dùng (`auth_rate_limits` theo E5, `outbox_messages` theo E7) | **25 model.** Pivot đi qua `belongsToMany(...)->using(UtcPivot::class)->withPivot('created_at')`. **Sửa 26/11/2026 sau review toàn nhánh, người dùng duyệt:** `Pivot` mặc định kế thừa thẳng Eloquent Model, đọc `created_at` theo giờ app và mất micro giây (`12:00:00.123456Z` thành `05:00:00Z`). Vì vậy có `App\Models\UtcPivot` dùng chung cho 2 pivot (`UPDATED_AT = null`, override `getUpdatedAtColumn()`, cast `created_at` immutable), cùng trait `App\Models\Concerns\UsesUtcDatetimes` với `Model`. Không viết model Eloquent cho `auth_rate_limits`/`outbox_messages`; bản PDO vẫn chuyển sang Legacy và vẫn chạy tới P4/P8. `schema_migrations` không có model | **Ban đầu (23/11):** lệch số lượng so với roadmap; chưa có class Pivot. **Hiện trạng đã bàn giao:** 25 model, 1 `UtcPivot` dùng chung cho 2 pivot; roadmap P3 đã đồng bộ. Với custom pivot, `attach()` nhiều ID chạy `save()` từng dòng, không nguyên tử (xem "Rủi ro đã ghi nhận") |
| Q-P3-2 | Enum nào | 5 enum của roadmap + **`ShowtimeSeatStatus`** (`showtime_seats.status`, lõi của sơ đồ ghế P5 và hold P7). Các cột `CHECK IN (...)` khác (movies, users, idempotency, refunds, reviews, provider…) giữ `string` tới khi module của nó được port | **Ban đầu:** thêm 1 enum ngoài roadmap. **Hiện trạng:** 6 enum; roadmap P3 đã ghi 6 enum. Cột nào cast enum thì model đọc giá trị lạ sẽ ném `ValueError`; test enum = CHECK chặn lệch |
| Q-P3-3 | Múi giờ. P1 giữ `app.timezone = Asia/Ho_Chi_Minh`, DB lưu UTC, `database.connections.mysql.timezone = +00:00`. Mặc định Eloquent **không đổi múi giờ**: đọc `'2026-06-01 12:00:00'` thành 12:00 giờ VN (lệch 7 giờ), `created_at` ghi giờ VN. Binding `DateTimeInterface` trong query builder cũng không đổi múi giờ và **cắt microsecond** (`Grammar::getDateFormat()` = `Y-m-d H:i:s`) | (a) Base model: chuỗi từ DB hiểu là UTC, giá trị ghi xuống đổi về UTC trước khi format `Y-m-d H:i:s.u`. (b) `App\Database\UtcMySqlConnection extends MySqlConnection`, override `prepareBindings()` để mọi `DateTimeInterface` được đổi về UTC rồi format `Y-m-d H:i:s.u`; đăng ký bằng `Connection::resolverFor('mysql', …)` trong `AppServiceProvider::register()`. Phương án bị bác: đổi `app.timezone` sang UTC (đảo quyết định P1, ảnh hưởng hiển thị của code cũ) | Mọi query Laravel có binding thời gian đổi hành vi. Hiện chỉ code P1/P2 dùng `DB::` và không bind `DateTimeInterface` (grep Task 2 Step 1 xác nhận lại) |
| Q-P3-4 | `showtime_seats` có PK kép `(showtime_id, seat_id)`, Eloquent không hỗ trợ | `ShowtimeSeat`: `$primaryKey = null`, `$incrementing = false`, override `setKeysForSaveQuery()` và `setKeysForSelectQuery()` lọc theo **giá trị gốc** của **cả 2** cột (test có dòng trùng từng thành phần của PK để bắt việc thiếu một trong hai). `delete()` ném `LogicException` (mặc định khi không có key) — không xóa inventory (AGENTS 3.4). Chuyển trạng thái ghế có khóa + kiểm số dòng vẫn là việc của P7 (query builder) | `getKey()` luôn `null`, nên mọi API dựa vào identity của model không dùng được cho `ShowtimeSeat`: `find()`, `delete()`, route model binding, `is()`/`isNot()` (hai dòng khác nhau có thể bị coi là một), `Collection::modelKeys()`/`find()`/`unique()` theo key. Dùng `where('showtime_id', …)->where('seat_id', …)->first()`. `newQuery()`, insert và `Showtime::seats()` vẫn dùng được |
| Q-P3-5 | Nơi chạy test model và cách dọn dữ liệu | `tests/Feature/Models/` (suite `feature`), chạy trên verify dùng chung `cbcancelapiverify20261030a`, DB `cinema_booking_test`, UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`. Transaction mở qua helper `GuardedTransaction` (hợp đồng ở Task 2 Interfaces). Thay vì kiểm lại sau mỗi lần Laravel có thể reconnect, helper **chặn reconnect**: `setReconnector()` ném lỗi trước khi mở transaction, nên `beginTransaction()` mất kết nối sẽ fail thay vì âm thầm mở transaction trên PDO mới (`ManagesTransactions::handleBeginTransactionException()` → `reconnect()`). PDO đã kiểm danh tính là PDO duy nhất được phép giữ transaction; mọi đường dọn dẹp rollback **trực tiếp trên PDO đó** khi Laravel và PDO lệch nhau (`setPdo()` đặt level về 0; `performRollBack(0)` dùng `getPdo()` hiện hành). Đường đổi PDO còn lại là gọi tay (`setPdo`/`purge`/`disconnect`), model test không được dùng (Task 2 Step 1b). Config chỉ có connection `mysql`, không tách read/write. Không `RefreshDatabase`/`DatabaseTransactions` (E10). Không cần disposable | Feature suite từ nay có ca ghi DB (trong transaction, rollback). Chạy feature suite trên stack dev sẽ đỏ ở guard — đúng ý đồ |
| Q-P3-6 | Task 1 đổi namespace trên working tree mà dev stack (`app`, `scheduler`, `worker`, đều `restart: unless-stopped`) đọc trực tiếp qua bind mount. Giữa Step 2 và Step 4, dev có thể nạp trạng thái dở dang (class cũ đã mất, classmap chưa dựng lại) | **Dev:** dừng các service đọc bind mount đang chạy (kể cả `restarting`) trước lần ghi đầu tiên; bật lại đúng các service đó sau khi autoload và `php -l` sạch; danh sách rỗng thì bỏ qua lệnh (không gọi `stop`/`start` không đối số). **Verify:** `app` và `db` giữ chạy. Theo D8 (`compose.verify.yaml:127`), `scheduler` **không được chạy** trên verify dùng chung: thấy nó chạy là lệch cấu hình ⇒ báo người dùng, dừng theo duyệt, **không** bật lại trừ khi có ngoại lệ duyệt riêng; kiểm lại bằng "Cổng D8" (Global Constraints) trước mỗi lượt PHPUnit của P3. Trước khi dừng service đầu tiên, ghi vào HANDOFF: định danh stack, trạng thái ban đầu, thao tác sẽ làm, phần còn chờ khôi phục. Lệnh cụ thể: Task 1 Step 0/6 | Dev ngừng phục vụ trong lúc làm Task 1. Không cần restart riêng sau đó, vì process khởi động lại đã nạp code mới |
| Q-P3-7 | Roadmap yêu cầu `test_relations_resolve` cho mỗi model | Thay bằng `SchemaCoverageTest` (kiểm **ánh xạ** FK ↔ `BelongsTo` của mọi model, không truy vấn) + `RelationDataTest` (truy vấn thật trên một chuỗi fixture, phủ mọi `HasMany`/`BelongsToMany` và phần lớn `BelongsTo`). Danh sách quan hệ chỉ kiểm ánh xạ ghi ở Task 4 | 9 nhóm quan hệ chưa có truy vấn thật tới khi module của chúng được port (P4–P9) |
| Q-P3-8 | Roadmap yêu cầu full suite = baseline, gồm destructive 17 ca. Task 2 đổi connection resolver (`UtcMySqlConnection` qua `AppServiceProvider`), mà suite destructive chạy Artisan `migrate`/`db:seed`/`cinema:baseline-mark` qua chính provider này, nên P3 **có** chạm code destructive dùng tới | **Chạy destructive** ở Task 4 trên một disposable verify mới, theo đúng quy trình P2: project `cbp3disposable20261125` (hoặc ngày thực tế), `up -d --wait --no-build db app` (không `--profile scheduler`), UUID mới ghi vào HANDOFF, `CINEMA_DESTRUCTIVE_DB_OK=1`, `phpunit.destructive.xml`, kỳ vọng `OK (17 tests, 2388 assertions)` và 0 bảng sau suite, teardown `down -v` **chỉ project đó**. Mỗi bước dựng/chạy/gỡ duyệt riêng | Thêm một lần dựng disposable (vài phút). Không có miễn trừ cần lập luận |

## Global Constraints

- Không đổi bảng, cột, constraint, migration hay `database/schema/mysql-schema.sql`. P3 không ghi DB ngoài transaction test có rollback.
- Base `App\Models\Model`: `$dateFormat = 'Y-m-d H:i:s.u'`; `$guarded = []` (roadmap: chỉ dùng nội bộ; FormRequest ở P4+ chỉ đưa `validated()` vào model).
- Lưu trữ UTC; `config('app.timezone')` giữ `'Asia/Ho_Chi_Minh'`; `database.connections.mysql.timezone` giữ `'+00:00'`.
- Tiền (`*_vnd`) cast `integer`, không float. `tinyint(1)` cast `boolean`. `json` cast `array`. Mọi `datetime(6)` cast `immutable_datetime`. Cột `date`/`time` (`movies.release_date`, `price_rules.local_start_time`/`local_end_time`) **không cast**, giữ chuỗi.
- Cột `binary`/`blob` và `users.password_hash` nằm trong `$hidden`. Cột generated (`seat_holds.active_session_id`, `payment_transactions.active_booking_id`) nằm trong `$guarded` của model đó. Nhận diện bằng `information_schema.COLUMNS.GENERATION_EXPRESSION <> ''`, **không** dùng `EXTRA LIKE '%GENERATED%'` (khớp nhầm `DEFAULT_GENERATED`).
- Bảng thiếu `updated_at` (`audit_logs`) đặt `const UPDATED_AT = null`.
- Model PDO cũ: chỉ đổi namespace và vị trí, **không sửa thân class**. `app/Core/*` giữ nguyên logic; chỉ được đổi dòng `use App\Models\…` trong `app/Core/AppContext.php` và `app/Core/SessionManager.php` (thuộc 82 caller của Task 1).
- **Cổng D8 (áp dụng trước mọi lượt PHPUnit của P3** trên verify dùng chung, gồm Task 1 Step 5, Task 2 Step 2b/4/6, Task 3 Step 2/4, Task 4 Step 1): `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile scheduler ps -a scheduler` ⇒ không `running`/`restarting`. Sai ⇒ không chạy PHPUnit, báo người dùng lệch D8, chỉ `stop scheduler` khi được duyệt, không bật lại.
- Test DB phải qua guard: `CINEMA_VERIFY_STACK=1`, `SELECT DATABASE()` = `cinema_booking_test`, `@@server_uuid` = `CINEMA_VERIFY_SERVER_UUID`. Với verify dùng chung, UUID là giá trị đã ghim trong HANDOFF (`ac980b57-…`), không đọc từ server. Riêng disposable ở Task 4 Step 1b dùng UUID đọc sau khi đã xác minh stack mới (xem bước đó).
- Lệnh PHPUnit có dạng `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete <đích>`. Thiếu `-e` ⇒ guard model test fail (đúng ý đồ). Baseline trước P3: unit 625, feature 36, integration 1694/33615, destructive 17, jsdom 9/9.
- Working tree dùng chung bind mount với stack dev (`./:/var/www/html`, cả `vendor/`). Đổi file ở Task 1 có hiệu lực ngay trên dev.

## Review Focus

1. **Lệch 7 giờ do múi giờ PHP.** Đọc `expires_at = '2026-06-01 12:00:00.123456'` phải ra `2026-06-01T12:00:00.123456Z`; gán `CarbonImmutable('2026-06-01 19:00:00.123456', 'Asia/Ho_Chi_Minh')` phải ghi `'2026-06-01 12:00:00.123456'`; `created_at` tự sinh phải gần `UTC_TIMESTAMP(6)` của DB (≤ 5 giây), không lệch 7 giờ. Test: `ModelDatetimeTest::test_read_write_is_utc_regardless_of_app_timezone`, `test_fresh_timestamps_are_utc` (Task 2).
2. **Binding thời gian trong `where` cắt microsecond hoặc sai múi giờ** — lỗi sẽ chỉ lộ ở P7 (so `expires_at` của hold). `DB::selectOne('SELECT CAST(? AS DATETIME(6)) AS v', [CarbonImmutable VN …123456])` phải trả `'… 12:00:00.123456'`. Test: `ModelDatetimeTest::test_query_binding_converts_to_utc_and_keeps_microseconds` (Task 2).
3. **`toArray()`/`toJson()` ném "Malformed UTF-8" hoặc lộ hash/ciphertext/mật khẩu** khi model có cột binary. Test: `SchemaCoverageTest::test_binary_columns_and_password_hidden` (đọc schema) và `RelationDataTest::test_chain_serializes_to_json` (Task 3).
4. **`create()` ghi vào cột generated** (`seat_holds.active_session_id`, `payment_transactions.active_booking_id`) → lỗi MySQL 3105 khi caller truyền nguyên mảng row cũ. Test: `SchemaCoverageTest::test_generated_columns_guarded`; `RelationDataTest` tạo `SeatHold` và `PaymentTransaction` có kèm cột generated trong mảng, giá trị DB vẫn do MySQL tính (Task 3).
5. **`ShowtimeSeat::save()`/`refresh()` chạm nhầm dòng** khi thiếu điều kiện `seat_id` (cả suất) hoặc thiếu `showtime_id` (cùng ghế ở suất khác), hoặc khi khóa đã bị gán lại trên instance. Test: `ShowtimeSeatKeyTest::test_save_updates_only_its_row`, `test_refresh_reloads_its_row`, `test_save_uses_original_keys`, `test_delete_refused` (Task 3).

---

## File Structure

| File | Trách nhiệm |
|---|---|
| `app/Legacy/Models/*.php` (24 file, chuyển từ `app/Models/`) | Model PDO cũ, chỉ đổi namespace |
| 82 file trong `app/`, `bin/`, `routes/`, `scripts/`, `tests/` (đếm lúc lập plan) | Đổi `App\Models\` → `App\Legacy\Models\` (cả dạng `App\\Models\\` trong chuỗi) |
| `app/Models/Model.php` | Base Eloquent: `$dateFormat`, `$guarded`, đọc/ghi UTC |
| `app/Database/UtcMySqlConnection.php` | `prepareBindings()`: `DateTimeInterface` → UTC, `Y-m-d H:i:s.u` |
| `app/Providers/AppServiceProvider.php` | Thêm `Connection::resolverFor('mysql', …)` trong `register()` |
| `app/Enums/{BookingStatus,HoldStatus,PaymentStatus,ShowtimeStatus,TicketStatus,ShowtimeSeatStatus}.php` | Backed enum `string` |
| `app/Models/{AuditLog,Booking,BookingAccessToken,BookingConcession,BookingItem,Cinema,Concession,Genre,IdempotencyKey,Movie,PaymentNotification,PaymentReview,PaymentTransaction,PriceRule,Refund,Role,Room,Seat,SeatHold,SeatType,Showtime,ShowtimeSeat,Ticket,User,UserSession}.php` | 25 model |
| `tests/Support/VerifyDatabaseIdentity.php` | Preflight dùng chung: marker verify, tên DB, UUID server |
| `storage/framework/mutants/` (gitignore, tạm) | Bản đột biến của `GuardedTransaction` cho bước RED, xóa sau khi chạy |
| `tests/Support/GuardedTransaction.php` | `open()`/`close()`: chặn reconnect, kiểm danh tính PDO trước `BEGIN`, chỉ PDO đó được giữ transaction, rollback trực tiếp trên PDO đó khi Laravel lệch |
| `tests/Feature/Models/GuardedTransactionTest.php` | Task 2: các nhánh lỗi của `open()`/`close()` (DB sai, transaction có sẵn, listener ném sau `BEGIN`, reconnect bị chặn, level lệch) |
| `tests/Feature/Models/ModelTestCase.php` | Giữ connection và PDO sở hữu transaction; `setUp` gọi `open()`, `tearDown` gọi `close()` |
| `tests/Feature/Models/ModelDatetimeTest.php` | Task 2: UTC, microsecond, binding |
| `tests/Feature/Models/EnumCheckConstraintTest.php` | Task 2: enum = CHECK |
| `tests/Feature/Models/SchemaCoverageTest.php` | Task 3: bảng↔model, FK↔BelongsTo, cast, hidden, guarded |
| `tests/Feature/Models/RelationDataTest.php` | Task 3: chuỗi fixture thật, quan hệ resolve, JSON |
| `tests/Feature/Models/ShowtimeSeatKeyTest.php` | Task 3: PK kép |

---

### Task 0: Precheck và nhánh

**Files:** không đổi file.

- [x] **Step 1:** `git status --short` chỉ có 9 file legacy untracked và plan này, cộng `.claude/settings.local.json` **nếu** global ignore không đọc được (có hay không đều hợp lệ); staged/tracked diff rỗng. Branch hiện tại tùy ý, miễn `git rev-parse HEAD` và `git rev-parse main` đều là `3f0c5934818b95e2a7fefde58f27c9e4ffe39427`.
- [x] **Step 2 (duyệt Git):** `git switch -c feature/laravel-p3-models 3f0c5934818b95e2a7fefde58f27c9e4ffe39427`.
- [x] **Step 3 (người dùng tự bật stack verify; Opus chỉ đọc, duyệt Docker):** (25/11/2026: `app` running, `db`/`mailpit` healthy, không có container `scheduler`; env `1/test/cinema_booking_test`; UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`; MySQL 8.4.11; 37 bảng; `migrations` 4 dòng.) `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` → `1` / `test` / `cinema_booking_test`; `SELECT @@server_uuid` = `ac980b57-d44b-11f1-bed6-eea7761b6d84`; số bảng = 37.

### Task 1: Chuyển model PDO sang `App\Legacy\Models`

**Files:**
- Move: `app/Models/*.php` (24 file) → `app/Legacy/Models/` bằng `git mv` (giữ lịch sử).
- Modify: mọi file ngoài `docs/`, `HANDOFF.md`, `TASKS.md`, `vendor/`, `research/`, `graphify-out/` có `App\Models\` hoặc `App\\Models\\`.

**Interfaces:**
- Produces: `App\Legacy\Models\{AuthRateLimit,Booking,…,UserSession,HealthModel}` — cùng tên class, cùng API như trước. `app/Models/` trống sau task này.

- [x] **Step 0 (duyệt Docker, Q-P3-6), trước mọi thay đổi file:** (25/11: dev `app`/`scheduler`/`worker` stop; `scheduler`/`worker` exit 137; verify không có scheduler.)
  Thứ tự cố định: (1) đọc cả hai stack, (2) ghi HANDOFF, (3) mới `stop`.
  1. Dev: `docker compose -f compose.yaml -p cinema_booking --profile dev ps -a`. Verify: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile scheduler ps -a`. `R_dev` = các service trong `{app, scheduler, worker}` của dev ở `running`/`restarting`. Verify `scheduler` đang chạy ⇒ xử lý theo Cổng D8 trước khi đi tiếp.
  2. Ghi vào HANDOFF một bảng **theo từng service**: stack (`-f`/`-p`), service, trạng thái ban đầu, thao tác sẽ làm (`stop`/không), trạng thái hiện tại (`chờ dừng`). Sau mỗi lệnh `stop`/`start` cập nhật cột trạng thái hiện tại (`đã dừng` → `đã khôi phục`), để phiên sau đối chiếu nếu bị ngắt.
  3. Nếu `R_dev` rỗng: bỏ qua `stop`. Ngược lại `docker compose -f compose.yaml -p cinema_booking --profile dev stop <từng service trong R_dev>`. `ps -a` lại: không service nào trong `{app, scheduler, worker}` của dev ở `running`/`restarting`; `db` vẫn `healthy`. Verify `app`/`db` giữ chạy.
  - Ghi chú: `--profile dev` chỉ làm `worker`/`mailpit` khả dụng; target service tường minh giới hạn phạm vi `stop`/`start`.
- [x] **Step 1:** (Codex writer: 82 caller, chênh 0.) Lập danh sách caller từ root repo: hợp của `rg -l -F 'App\Models\' .` và `rg -l -F 'App\\Models\\' .`, cùng loại trừ `-g '!{docs,vendor,research,graphify-out,storage}/**' -g '!HANDOFF.md' -g '!TASKS.md'` (lúc lập plan: 82 file; ghi con số thật vào HANDOFF).
- [x] **Step 2:** (Codex writer dùng move filesystem thay `git mv`, vì writer không chạy Git mutation; Git nhận rename khi stage.) `git mv` 24 file; trong mỗi file đổi `namespace App\Models;` → `namespace App\Legacy\Models;`. Script thay chuỗi đặt ở scratchpad, không commit.
- [x] **Step 3:** (Codex writer; Opus kiểm byte độc lập: 24 model chỉ đổi `namespace`, 82 caller 0 dòng khác.) Thay `App\Models\` → `App\Legacy\Models\` và `App\\Models\\` → `App\\Legacy\\Models\\` trong danh sách Step 1. Kiểm: lệnh `rg` ở Step 1 chạy lại ra 0 file; `rg -n 'namespace App\\Models' app` ra 0 dòng; không chuỗi nào thành `App\Legacy\Legacy\`.
- [x] **Step 4 (duyệt Docker):** (25/11: 6047 class, classmap 24 `App\Legacy\Models\*` / 0 `App\Models\*`; `php -l` 106 file fail=0.) trong container verify: `composer dump-autoload` (classmap vì `optimize-autoloader`), rồi `php -l` cho mọi file đã đổi → không lỗi.
- [x] **Step 5 (duyệt PHPUnit, sau Cổng D8):** (25/11: unit `OK (625 tests, 1549 assertions)`, feature `OK (36 tests, 120 assertions)`, integration `OK (1694 tests, 33615 assertions)` 11:40, 0 skipped/warning; số dòng 37 bảng trước = sau.) unit `OK (625 tests, …)` (assertion = 1549), feature `OK (36 tests, 120 assertions)`, integration `OK (1694 tests, 33615 assertions)` trên verify dùng chung. Trước/sau integration: 37 bảng, số dòng không đổi.
- [x] **Step 6 (duyệt Docker, Q-P3-6):** (25/11: `start app scheduler worker`; `app` running, `scheduler`/`worker` healthy; `/` 200, `/health` 200.) sau Step 4 (autoload + `php -l` sạch):
  - Verify: không bật `scheduler` (D8).
  - Dev: nếu `R_dev` rỗng thì bỏ qua. Ngược lại `docker compose -f compose.yaml -p cinema_booking --profile dev start <từng service trong R_dev>` (không `up`/`down`). Nếu `worker` thuộc `R_dev`: trước khi start, kiểm `db` `healthy` và `mailpit` `running` (dependency của `worker`, `compose.yaml:119-123`); `mailpit` không chạy ⇒ báo người dùng, không tự bật. `ps -a`: `app` (nếu thuộc `R_dev`) `running`; `scheduler`/`worker` (nếu thuộc `R_dev`) `healthy`. Nếu `app` thuộc `R_dev`, smoke: `curl -s -o /dev/null -w '%{http_code}'` tới `http://127.0.0.1:8080/` và `http://127.0.0.1:8080/health` đều `200`.
  - Step 5 chạy trước hay sau bước dev đều được (verify là project khác).
- [x] **Step 7 (duyệt Git):** (25/11: Codex review `APPROVED`, 0 finding; commit `04d1931`, 106 file = 24 rename + 82 modified.) commit `refactor(models): move pdo models to App\Legacy\Models` (stage từng path; rename + caller).

### Task 2: Base model UTC, connection binding, enum

**Files:**
- Create: `app/Models/Model.php`, `app/Database/UtcMySqlConnection.php`, `app/Enums/*.php` (6 file), `tests/Support/{VerifyDatabaseIdentity,GuardedTransaction}.php`, `tests/Feature/Models/{ModelTestCase,GuardedTransactionTest,ModelDatetimeTest,EnumCheckConstraintTest}.php`
- Modify: `app/Providers/AppServiceProvider.php` (`register()`)

**Interfaces:**
- Produces:
  - `abstract class App\Models\Model extends Illuminate\Database\Eloquent\Model` với `protected $dateFormat = 'Y-m-d H:i:s.u'`, `protected $guarded = []`, override `protected function asDateTime($value)` (chuỗi DB parse theo UTC; kết quả luôn `->utc()`) và `public function fromDateTime($value)` (đổi về UTC rồi format `$dateFormat`; `null`/rỗng giữ nguyên).
  - `final class App\Database\UtcMySqlConnection extends Illuminate\Database\MySqlConnection`, override `public function prepareBindings(array $bindings): array`.
  - Enum `string`-backed, tên case PascalCase của giá trị:
    - `BookingStatus`: `pending_payment`, `confirmed`, `expired`, `cancelled`
    - `HoldStatus`: `active`, `consumed`, `released`, `expired`
    - `PaymentStatus`: `creating`, `pending`, `unknown`, `succeeded`, `failed`, `expired`
    - `ShowtimeStatus`: `draft`, `open`, `closed`, `cancelled`, `completed`
    - `TicketStatus`: `issued`, `checked_in`, `void`
    - `ShowtimeSeatStatus`: `available`, `held`, `pending_payment`, `sold`, `blocked`
  - `final class App\Tests\Support\VerifyDatabaseIdentity`, `public static function assert(PDO $pdo, string $expectedDb = 'cinema_booking_test'): void` — preflight dùng chung: env `CINEMA_VERIFY_STACK === '1'`, `CINEMA_VERIFY_SERVER_UUID` là UUID canonical lowercase, `SELECT DATABASE() AS db, @@server_uuid AS uuid` trên `$pdo` khớp `$expectedDb` và env. Sai ⇒ `RuntimeException` (không phụ thuộc class test nào).
  - `final class App\Tests\Support\GuardedTransaction`, hai hàm tĩnh:
    - `open(Illuminate\Database\Connection $connection, Closure $verify): PDO` (`$verify(PDO): void` ném khi sai).
      - Tiền điều kiện: `$pdo = $connection->getPdo()`; `transactionLevel() === 0` **và** `$pdo->inTransaction() === false`, sai ⇒ `LogicException`, chưa đụng gì.
      - `$verify($pdo)`; `$connection->setReconnector(fn () => throw new LogicException('reconnect bị chặn trong model test'))`.
      - `beginTransaction()` nằm **trong** khối try. Sau khi gọi: yêu cầu `$connection->getPdo() === $pdo`, `$pdo->inTransaction()`, level `=== 1`.
      - Bất kỳ lỗi nào từ lúc gọi `beginTransaction()` (kể cả listener `TransactionBeginning` ném sau native `BEGIN`): gọi `close($connection, $pdo)` rồi ném lại lỗi gốc; nếu `close` cũng ném thì ném `RuntimeException` chứa message cả hai, `previous` = lỗi gốc.
      - Trả về `$pdo`.
    - `close(Illuminate\Database\Connection $connection, PDO $pdo): void` — luôn thử đóng transaction trên `$pdo` trước khi ném bất cứ gì. So danh tính PDO bằng `$connection->getRawPdo()` (không gọi `getPdo()`, vì nó có thể chạy resolver lazy và ném).
      1. Nếu `transactionLevel() > 0` và `getRawPdo() === $pdo`: `$connection->rollBack(0)` trong try; lỗi (kể cả mất kết nối, khi Laravel đặt level về 0 và xóa PDO) được giữ lại, không ném ngay.
      2. Nếu `$pdo->inTransaction()` vẫn `true` (Laravel lệch hoặc bước 1 lỗi): `$pdo->rollBack()` trực tiếp trong try, ghi nhận vi phạm hoặc lỗi.
      3. Nếu `getRawPdo() !== $pdo` hoặc `transactionLevel() !== 0`: ghi nhận vi phạm.
      4. Hậu điều kiện: `$pdo->inTransaction() === false` (nếu chính lời gọi này ném vì mất kết nối thì coi là không xác nhận được). Không đạt ⇒ `RuntimeException('cleanup failed: …')` kèm mọi lỗi đã giữ. Đạt nhưng có vi phạm/lỗi ⇒ `LogicException` liệt kê chúng. Không khôi phục reconnector (app bị dựng lại mỗi test).
    - Cả hai hàm: lỗi gốc của `open()` được ném lại nguyên vẹn khi cleanup thành công; khi cleanup cũng lỗi thì `RuntimeException` có message phân biệt "lỗi BEGIN/verify" và "lỗi dọn", `previous` = lỗi gốc.
  - `abstract class App\Tests\Feature\Models\ModelTestCase extends App\Tests\TestCase`, `protected ?Connection $connection = null`, `protected ?PDO $transactionPdo = null`. `setUp()`: `parent::setUp()`; `$this->connection = DB::connection('mysql')`; `$this->transactionPdo = GuardedTransaction::open($this->connection, fn (PDO $pdo) => VerifyDatabaseIdentity::assert($pdo))`. `tearDown()`: nếu `$this->transactionPdo !== null` thì `GuardedTransaction::close($this->connection, $this->transactionPdo)`; `parent::tearDown()` trong `finally`. `open()` ném ⇒ `$transactionPdo` vẫn `null`, `open()` đã tự dọn; thân test không chạy (PHPUnit không chạy test khi `setUp` ném). Mọi class trong `tests/Feature/Models/` kế thừa lớp này, **trừ** `GuardedTransactionTest` (cần tự điều khiển transaction); kể cả class chỉ đọc `information_schema` cũng kế thừa để `DATABASE()` chắc chắn là DB verify.

- [x] **Step 1:** `rg -n 'DB::|->table\(' app database --glob '!app/Legacy/**'` và xác nhận không chỗ nào bind `DateTimeInterface` (Q-P3-3). Có ⇒ dừng, báo người dùng.
- [x] **Step 1b (rà source, trước mỗi lần RED/GREEN của Task 2 và Task 3):** đọc **toàn bộ** lời gọi DB, câu SQL và helper/fixture mà các file trong `tests/Feature/Models/` và `tests/Support/{GuardedTransaction,VerifyDatabaseIdentity}.php` gọi tới (không chỉ hit của regex). `rg -n -i 'reconnect|purge|disconnect|setPdo|setReconnector|setDefaultConnection|setConnection|::on\(|->on\(|app\(.db.\)|make\(.db.\)|connection\(|DB::build|new PDO|getPdo\(\)->|->exec\(|unprepared|statement|commit|start transaction|savepoint|set (session|global)|Schema::'` dùng để định hướng. Quy tắc: (a) ngoài `GuardedTransaction`, `GuardedTransactionTest`, `ModelTestCase`: không đổi connection/PDO, không tạo PDO/connection mới, không gọi thẳng PDO, không SQL điều khiển transaction hay `SET`, không DDL; mọi truy cập DB qua `$this->connection`, Eloquent hoặc facade `DB` của connection `mysql` đã pin; (b) trong `GuardedTransactionTest`, `setPdo`/`reconnect`/`getPdo()->beginTransaction()` chỉ nằm trong ca kiểm nhánh lỗi tương ứng; (c) comment/tên biến khớp regex thì bỏ qua. Ghi kết quả đọc (danh sách lời gọi DB và kết luận) vào báo cáo task.
- [x] **Step 2: Viết test fail.** Model test dùng lớp ẩn danh `new class extends \App\Models\Model { protected $table = 'user_sessions'; protected $casts = ['expires_at' => 'immutable_datetime']; }`, fixture `sid_hash = random_bytes(32)`.
  - `ModelDatetimeTest::test_datetime6_round_trip_keeps_microseconds`: lưu `expires_at = CarbonImmutable::parse('2026-06-01 12:00:00.123456', 'UTC')`; `DB::selectOne('SELECT expires_at FROM user_sessions WHERE id = ?', [$model->getKey()])->expires_at === '2026-06-01 12:00:00.123456'`; `fresh()->expires_at->format('Y-m-d H:i:s.u') === '2026-06-01 12:00:00.123456'`.
  - `test_read_write_is_utc_regardless_of_app_timezone`: `assertSame('Asia/Ho_Chi_Minh', date_default_timezone_get())`; gán `CarbonImmutable::parse('2026-06-01 19:00:00.123456', 'Asia/Ho_Chi_Minh')` → raw `'2026-06-01 12:00:00.123456'`; `fresh()->expires_at->toIso8601ZuluString('microsecond') === '2026-06-01T12:00:00.123456Z'`, `->getTimezone()->getName()` ∈ `{'UTC', '+00:00'}`.
  - `test_fresh_timestamps_are_utc`: sau `save()`, `abs(TIMESTAMPDIFF(MICROSECOND, created_at, UTC_TIMESTAMP(6))) <= 5_000_000` (đo bằng SQL trên dòng vừa ghi); `created_at` raw có 6 chữ số thập phân.
  - `test_query_binding_converts_to_utc_and_keeps_microseconds`: `DB::selectOne('SELECT CAST(? AS DATETIME(6)) AS v', [CarbonImmutable::parse('2026-06-01 19:00:00.123456', 'Asia/Ho_Chi_Minh')])->v === '2026-06-01 12:00:00.123456'`; và `$this->connection` là `UtcMySqlConnection`.
  - `test_guard_checks_transaction_pdo`: sau `setUp`, `$this->transactionPdo === $this->connection->getPdo()`, `$this->transactionPdo->inTransaction()` và `$this->connection->transactionLevel() === 1`.
  - `GuardedTransactionTest extends App\Tests\TestCase` (không DML). Thuộc tính `?Connection $connection`, `?PDO $heldPdo` (PDO có thể còn giữ transaction khi ca fail giữa chừng). `setUp`: `$this->connection = DB::connection('mysql')`, `VerifyDatabaseIdentity::assert($this->connection->getPdo())`, level `0`. `tearDown` (trong `finally` trước `parent::tearDown()`): với `$heldPdo` và `connection->getPdo()`, PDO nào `inTransaction()` thì `rollBack()` trực tiếp.
    - `test_refuses_wrong_database`: `VerifyDatabaseIdentity::assert($pdo, 'cinema_booking')` ⇒ `RuntimeException`.
    - `test_no_transaction_when_verify_fails`: `$verify` ném ⇒ `open()` ném lại; level `0`; `getPdo()->inTransaction() === false`.
    - `test_refuses_when_pdo_already_in_transaction`: `$heldPdo = getPdo()`, `$heldPdo->beginTransaction()` trực tiếp (Laravel vẫn báo level 0); `open()` ⇒ `LogicException`; `$verify` không được gọi.
    - `test_cleans_up_when_listener_throws_after_begin`: đăng ký listener `Illuminate\Database\Events\TransactionBeginning` ném `RuntimeException('listener')`; `$heldPdo = getPdo()`; `open()` ném đúng exception đó; `$heldPdo->inTransaction() === false`; level `0`.
    - `test_reconnect_blocked_while_open`: `$heldPdo = open(..., valid)`; gọi `$this->connection->reconnect()` trong try/catch cục bộ, ghi lại exception; assert exception là `LogicException`, `getRawPdo() === $heldPdo`, `$heldPdo->inTransaction()` vẫn `true`; `close()` không ném; sau đó `inTransaction() === false`.
    - `test_close_rolls_back_pdo_when_level_desynced`: `$heldPdo = open(..., valid)`; `$this->connection->setPdo($heldPdo)` (level về 0, PDO vẫn mở); assert `$heldPdo->inTransaction()` ngay trước `close()`; gọi `close()` trong try/catch cục bộ, ghi lại exception; assert exception là `LogicException` (không phải `RuntimeException`) **và** `$heldPdo->inTransaction() === false`.
    - Các ca kỳ vọng exception đều bắt cục bộ rồi mới kiểm hậu điều kiện, không dùng `expectException()` (vì nó dừng ca ở chỗ ném).
- [x] **Step 2b: đột biến RED cho `GuardedTransaction`** (sau Step 3, trước Step 4, sau Cổng D8). Mỗi đột biến một thư mục `storage/framework/mutants/<tên>/` (gitignore, container đọc được qua bind mount), gồm `GuardedTransaction.php` (cùng namespace/tên class) và `prepend.php`. `prepend.php` `require` file mutant, rồi ngay trong cùng tiến trình kiểm `(new ReflectionClass(App\Tests\Support\GuardedTransaction::class))->getFileName()` là đường dẫn mutant, sai ⇒ `fwrite(STDERR, …); exit(97);`, đúng ⇒ in đường dẫn ra STDERR. Chạy: `php -d auto_prepend_file=storage/framework/mutants/<tên>/prepend.php vendor/bin/phpunit --filter <ca> tests/Feature/Models/GuardedTransactionTest.php` (không dùng `php -r`: CLI bỏ qua `auto_prepend_file` với `-r`). Output phải có dòng đường dẫn mutant. Hai đột biến, mỗi cái làm đúng ca tương ứng đỏ ở assertion hậu điều kiện:
    - `no-reconnect-block`: bỏ `setReconnector(...)` ⇒ `test_reconnect_blocked_while_open` đỏ vì reconnect đã chạy (không có `LogicException`, `getRawPdo() !== $heldPdo`).
    - `close-via-laravel-only`: bỏ bước 2 của `close` ⇒ `test_close_rolls_back_pdo_when_level_desynced` đỏ vì `$heldPdo` vẫn mở (dù `close()` có ném).
    - Xong chỉ xóa hai thư mục mutant do lượt này tạo; `git status` không đổi.
  - `EnumCheckConstraintTest::test_enum_cases_equal_check_constraint_values` (data provider 6 ca: enum → `ck_bookings_status`, `ck_seat_holds_status`, `ck_payment_transactions_status`, `ck_showtimes_status`, `ck_tickets_state`, `ck_showtime_seats_status`): đọc `CHECK_CLAUSE` từ `information_schema.CHECK_CONSTRAINTS` (`CONSTRAINT_SCHEMA = DATABASE()`), lấy giá trị bằng `/_utf8mb4'([^']*)'/`, sort, `assertSame` với `array_column(Enum::cases(), 'value')` đã sort; constraint không tồn tại ⇒ fail (không skip).
- [x] **Step 3:** Tạo đầy đủ `VerifyDatabaseIdentity`, `GuardedTransaction`, `ModelTestCase` (hạ tầng test, cần có trước RED để test model chạy được tới assertion), 6 enum, và `app/Models/Model.php` **chỉ** với `$dateFormat` + `$guarded` (chưa override). Chạy Step 1b.
- [x] **Step 4 (duyệt PHPUnit): RED.** Sau Cổng D8. `vendor/bin/phpunit … tests/Feature/Models` → `GuardedTransactionTest`, `test_guard_checks_transaction_pdo`, `EnumCheckConstraintTest` + `test_datetime6_round_trip_keeps_microseconds` PASS (bản gốc; hai đột biến ở Step 2b đã đỏ đúng ca); `test_read_write_is_utc…`, `test_fresh_timestamps_are_utc`, `test_query_binding…` FAIL với độ lệch 7 giờ/mất microsecond. Dán output thật. (Ca microsecond xanh ngay ở bước này là bằng chứng `$dateFormat` đủ cho round trip, phần đỏ là múi giờ.)
- [x] **Step 5:** Thêm override `asDateTime`/`fromDateTime`, `UtcMySqlConnection`, đăng ký `resolverFor` trong `AppServiceProvider::register()`. Comment tiếng Việt nêu lý do (Laravel không đổi múi giờ khi format). Chuỗi không khớp `Y-m-d H:i:s.u`/`Y-m-d H:i:s` ⇒ để parent xử lý rồi `->utc()`, không nuốt lỗi.
- [x] **Step 6 (duyệt PHPUnit): GREEN.** Sau Cổng D8. `tests/Feature/Models` toàn PASS; unit `625`, feature `36 + số ca mới`, không skipped/warning. Sau test: `SELECT COUNT(*) FROM user_sessions` bằng trước test.
- [x] **Step 7 (duyệt Git):** commit `feat(models): utc base model, datetime bindings and status enums`.  (`d4f8b51`)

### Task 3: 25 model, quan hệ, cast

**Files:**
- Create: 25 file `app/Models/*.php` (danh sách ở File Structure), `tests/Feature/Models/{SchemaCoverageTest,RelationDataTest,ShowtimeSeatKeyTest}.php`

**Interfaces:**
- Consumes: `App\Models\Model`, 6 enum, `ModelTestCase` (Task 2).
- Produces: `final class` mỗi model, `extends App\Models\Model`, tên bảng theo suy luận mặc định của Eloquent (test kiểm `getTable()`). Cast khai báo trong `protected function casts(): array`.

**Quan hệ `BelongsTo`** (một quan hệ cho mỗi FK; tên cố định để P4–P9 dùng):

| Model | Method → model (cột) |
|---|---|
| AuditLog | `actor()` → User (`actor_user_id`) |
| BookingAccessToken | `booking()` → Booking |
| BookingConcession | `booking()`, `concession()` |
| BookingItem | `booking()` (`booking_id`) |
| Booking | `user()`, `visitorSession()` → UserSession (`session_id`), `showtime()`, `hold()` → SeatHold (`hold_id`), `confirmedPayment()` → PaymentTransaction (`confirmed_payment_id`) |
| PaymentNotification | `transaction()` → PaymentTransaction (`transaction_id`) |
| PaymentReview | `transaction()`, `resolver()` → User (`resolved_by`) |
| PaymentTransaction | `booking()` |
| PriceRule | `cinema()`, `seatType()` |
| Refund | `transaction()`, `review()` → PaymentReview (`review_id`), `requester()`/`approver()`/`executor()` → User (`requested_by`/`approved_by`/`executed_by`) |
| Room | `cinema()` |
| SeatHold | `visitorSession()` → UserSession (`session_id`), `showtime()` |
| Seat | `room()`, `seatType()` |
| ShowtimeSeat | `showtime()`, `seat()`, `seatType()`, `hold()` → SeatHold, `booking()` |
| Showtime | `movie()`, `room()` |
| Ticket | `bookingItem()`, `checkedInBy()` → User (`checked_in_by`) |
| UserSession | `user()` |

FK kép chỉ có một cặp cột trỏ vào `id` của bảng cha; `BelongsTo` dùng đúng cặp đó (vd `fk_bookings_confirmed_payment` → `confirmed_payment_id`↔`id`). Ngoại lệ duy nhất: `fk_booking_items_showtime_seat` (không cột nào trỏ vào `id`) — không có quan hệ, ghi trong `SchemaCoverageTest::EXEMPT_FKS`.

**Quan hệ ngược và pivot:** `Showtime::seats(): HasMany<ShowtimeSeat>`, `Booking::items(): HasMany<BookingItem>`, `Booking::tickets(): HasMany<Ticket>`, `Booking::concessions(): HasMany<BookingConcession>`, `Booking::payments(): HasMany<PaymentTransaction>`, `SeatHold::showtimeSeats(): HasMany<ShowtimeSeat>` (`hold_id`; roadmap ghi `showtimeSeat()` số ít nhưng một hold giữ nhiều ghế), `Room::seats(): HasMany<Seat>`, `Movie::showtimes(): HasMany<Showtime>`, `User::roles(): BelongsToMany<Role>` (`user_roles`, `withPivot('created_at')`), `Movie::genres(): BelongsToMany<Genre>` (`movie_genres`, `withPivot('created_at')`). Không thêm quan hệ ngược khác (YAGNI). Mọi method quan hệ khai báo return type.

**Cast enum:** `Booking.status` BookingStatus, `SeatHold.status` HoldStatus, `PaymentTransaction.status` PaymentStatus, `Showtime.status` ShowtimeStatus, `Ticket.state` TicketStatus, `ShowtimeSeat.status` ShowtimeSeatStatus.

**Riêng:** `AuditLog::UPDATED_AT = null`; `SeatHold::$guarded = ['active_session_id']`; `PaymentTransaction::$guarded = ['active_booking_id']`; `ShowtimeSeat` theo Q-P3-4; `User` chưa implement `Authenticatable` (P4).

- [x] **Step 1: Viết test fail.**
  - `SchemaCoverageTest` (đọc `information_schema`, không ghi), hằng `MODELS` = map bảng → class 25 dòng, `RETIRED = ['auth_rate_limits', 'outbox_messages', 'schema_migrations']`, `PIVOTS = ['movie_genres', 'user_roles']`, `FRAMEWORK = ['migrations','sessions','cache','cache_locks','jobs','job_batches','failed_jobs']`, `EXEMPT_FKS = ['fk_booking_items_showtime_seat']`:
    - `test_every_business_table_has_exactly_one_model`: tập bảng của `DATABASE()` trừ `RETIRED ∪ PIVOTS ∪ FRAMEWORK` = `array_keys(MODELS)`; mỗi class `(new $class)->getTable()` = key.
    - `test_every_foreign_key_has_belongs_to`: với mỗi FK (`KEY_COLUMN_USAGE`, `REFERENCED_TABLE_NAME IS NOT NULL`) của bảng trong `MODELS` và không thuộc `EXEMPT_FKS`: đúng 1 cặp cột có `REFERENCED_COLUMN_NAME = 'id'`; có method public khai báo return type `BelongsTo` trên model con mà `getForeignKeyName()` = cột đó, `getOwnerKeyName()` = `'id'`, `getRelated()->getTable()` = bảng cha. Ngược lại, mọi method `BelongsTo` của model đều ứng với một FK (không quan hệ "bịa").
    - `test_casts_follow_column_types`: với mỗi cột của bảng trong `MODELS`: `datetime(6)` ⇒ cast `immutable_datetime`; tên kết thúc `_vnd` ⇒ `integer`; `tinyint(1)` ⇒ `boolean`; `json` ⇒ `array`; `date`/`time` ⇒ không có cast; 6 cột enum ⇒ đúng class enum.
    - `test_binary_columns_and_password_hidden`: mọi cột `binary`/`varbinary`/`blob` và `users.password_hash` ∈ `getHidden()`.
    - `test_generated_columns_guarded`: tập cột có `GENERATION_EXPRESSION <> ''` của bảng trong `MODELS` đúng bằng `{seat_holds.active_session_id, payment_transactions.active_booking_id}` (bắt cột generated mới thêm mà chưa guard); mỗi cột ∈ `getGuarded()` và `isFillable()` = false. Không dùng `EXTRA`.
    - `test_timestamps_match_columns`: bảng không có `updated_at` ⇒ `getUpdatedAtColumn() === null`; bảng có ⇒ `'updated_at'`.
  - `RelationDataTest extends ModelTestCase`, hậu tố ngẫu nhiên cho mọi natural key (`public_code`, `code`, `slug`, `email`, `sku`):
    - `test_chain_relations_resolve`: tạo bằng `Model::create()` chuỗi Cinema → SeatType → Room → Seat → Movie → Genre (+ `movie->genres()->attach(id, ['created_at' => …])`) → Showtime (`open`) → ShowtimeSeat (`available`, `hold_id`/`booking_id`/`expires_at` null) → User → Role (+ attach) → UserSession → SeatHold (`active`, mảng truyền vào có `active_session_id => 999999`) → **một lần `save()`** đổi ShowtimeSeat sang `held` cùng `hold_id` + `expires_at` (thỏa `ck_showtime_seats_held_nulls` và FK `(hold_id, showtime_id)`) → Booking (`pending_payment`, `user_id` = User, `session_id` = UserSession, `hold_id` = SeatHold, `confirmed_payment_id` null, `total_vnd = subtotal_vnd - discount_vnd`) → BookingItem (đúng cặp `(showtime_id, seat_id)` của inventory, snapshot + `final_price_vnd = unit_price_vnd - discount_vnd`) → Concession (`sku` có hậu tố ngẫu nhiên, `name`, `price_vnd` ≥ 0) + BookingConcession (FK booking + concession, `sku_snapshot`, `name_snapshot`, `quantity` 1, `unit_price_vnd` ≥ 0, `line_total_vnd = quantity * unit_price_vnd`) → PaymentTransaction (`fake`, `VND`, `pending`, số tiền dương, mảng có `active_booking_id => 999999`) → Ticket (`issued`, chép đủ 4 id từ booking item, `qr_token_hash` 32 byte). Ghế giữ `held` tới hết test, nên `ShowtimeSeat::booking` chỉ được kiểm ánh xạ. Cột `NOT NULL` dễ sót: `hard_expires_at` của hold, snapshot của suất và inventory, `row_index`/`col_index` khác nhau giữa các ghế; writer đọc `database/schema/mysql-schema.sql` cho đủ cột. Assert từng `BelongsTo` trong bảng trên (những cái chuỗi này chạm tới) trả đúng `id`; `Showtime::seats`, `SeatHold::showtimeSeats`, `Booking::items/tickets/payments/concessions`, `Room::seats`, `Movie::showtimes`, `User::roles`, `Movie::genres` đếm 1; `Booking::visitorSession`, `BookingConcession::booking/concession` trả đúng `id`; `SeatHold` raw `active_session_id` = `session_id` và `PaymentTransaction` raw `active_booking_id` = `booking_id` (MySQL tính, không phải 999999); `$booking->status === BookingStatus::PendingPayment`; `$booking->total_vnd` là `int`.
    - `test_chain_serializes_to_json`: `json_encode` mọi model của chuỗi với `JSON_THROW_ON_ERROR` không ném; JSON không chứa key `password_hash`, `sid_hash`, `qr_token_hash`, `qr_token_ciphertext`.
  - `ShowtimeSeatKeyTest extends ModelTestCase`. Fixture: 1 phòng, 2 ghế A/B, 2 suất S1/S2 cùng phòng; 3 dòng `showtime_seats`: (S1,A) đích, (S1,B) trùng `showtime_id`, (S2,A) trùng `seat_id`; giá 3 dòng khác nhau.
    - `test_save_updates_only_its_row`: đổi `price_vnd` của (S1,A) rồi `save()` ⇒ raw: (S1,A) đổi; (S1,B) và (S2,A) giữ giá cũ. Thiếu `seat_id` ⇒ (S1,B) đổi; thiếu `showtime_id` ⇒ (S2,A) đổi.
    - `test_save_uses_original_keys`: load (S1,A), gán `seat_id` = id ghế B (cùng phòng nên FK `(seat_id, room_id)` hợp lệ) và đổi `price_vnd`, `save()` ⇒ `QueryException` với `errorInfo[1] === 1062` (UPDATE lọc theo khóa gốc (S1,A) nên đụng PK của (S1,B)); sau exception đọc raw cả 3 dòng: giá và `seat_id` giữ nguyên. Lặp lại với instance mới của (S1,A), lần này gán `showtime_id` = S2 ⇒ `1062` (đụng (S2,A)), 3 dòng giữ nguyên. Nếu override dùng khóa hiện tại của một trong hai cột, UPDATE sẽ lọc theo dòng khác và âm thầm đổi giá dòng đó — hai lần lặp bắt từng cột.
    - `test_refresh_reloads_its_row`: load (S1,A); đổi giá cả 3 dòng bằng `DB::update` sang 3 giá trị khác nhau; lặp 2 lần, mỗi lần trên instance mới của (S1,A): lần 1 gán `seat_id` = B, lần 2 gán `showtime_id` = S2 (chưa save); `$this->connection->flushQueryLog()`, `enableQueryLog()` rồi `refresh()`. Assert mỗi lần: instance mang giá mới của (S1,A), `showtime_id` = S1, `seat_id` = A; câu SELECT duy nhất trong query log có `showtime_id` = ? **and** `seat_id` = ? (regex trên SQL, không phân biệt quote), bindings đúng `[S1, A]` (khóa gốc). Lý do kiểm SQL: `refresh()` dùng `firstOrFail()`, nên thiếu một predicate vẫn có thể tình cờ lấy đúng dòng.
    - `test_delete_refused`: `LogicException`, cả 3 dòng còn.
- [x] **Step 2 (duyệt PHPUnit): RED.** Sau Cổng D8. `tests/Feature/Models` → 3 class mới đỏ (class model chưa có). Dán output.
- [x] **Step 3:** Viết 25 model theo Interfaces + Global Constraints. Comment đầu file tiếng Việt 1–2 dòng (bảng nào, model PDO cũ tương ứng nếu có).
- [x] **Step 4 (duyệt PHPUnit): GREEN.** Sau Cổng D8. `tests/Feature/Models` PASS; unit 625; feature đủ; không skipped. Đếm dòng các bảng chạm tới trước/sau bằng nhau (rollback).
- [x] **Step 5 (duyệt Git):** commit `feat(models): eloquent models for full schema`.  (`a50ff4b`)

### Task 4: Regression, docs, review

**Files:** `HANDOFF.md`, `TASKS.md` (14.3), roadmap (checkbox P3 + ghi lệch Q-P3-1/Q-P3-2/`showtimeSeats`, và thay đổi độ phủ: `test_relations_resolve` từng model được thay bằng `SchemaCoverageTest` (kiểm **ánh xạ** FK ↔ `BelongsTo` của mọi model, không chạy truy vấn) + `RelationDataTest` (kiểm **truy vấn thật** chỉ trên chuỗi fixture đã chọn; quan hệ chỉ được kiểm ánh xạ: `AuditLog::actor`, `Refund::*`, `PaymentReview::*`, `PaymentNotification::transaction`, `BookingAccessToken::booking`, `PriceRule::*`, `Booking::confirmedPayment`, `Ticket::checkedInBy`, `ShowtimeSeat::booking`; mọi `HasMany`/`BelongsToMany` trong Interfaces đều có truy vấn thật trong `RelationDataTest`). Quyết định: Q-P3-7), plan này.

- [x] **Step 1 (duyệt PHPUnit):** trên verify dùng chung, sau Cổng D8: unit, feature, integration (`OK (1694 tests, 33615 assertions)`), jsdom 9/9.
- [x] **Step 1b (duyệt Docker + PHPUnit, Q-P3-8): destructive trên disposable mới.** Mỗi lệnh duyệt riêng; giữ nguyên một định danh `<P>` = project disposable (vd `cbp3disposable20261125`) từ đầu tới `down -v`.
  1. **Precheck:** `docker compose ls -a` và `docker volume ls` không có project/volume nào tên `<P>` (tránh dùng lại stack cũ).
  2. **Dựng:** `docker compose -f compose.verify.yaml -p <P> up -d --wait --no-build db app` (không `--profile scheduler`, nên không cần Cổng D8).
  3. **Xác minh danh tính, trước mọi opt-in:** qua `exec -T app`: `printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME CINEMA_DB_HOST` ⇒ `1` / `test` / `cinema_booking_test` / `db`; `SELECT VERSION(), DATABASE(), @@server_uuid` ⇒ `8.4.11`, `cinema_booking_test`, UUID **khác** `ac980b57-d44b-11f1-bed6-eea7761b6d84`; số bảng của `cinema_booking_test` = 0. Lệch bất kỳ ⇒ dừng, không opt-in. Ghi `<P>`, tên volume, UUID mới vào HANDOFF.
  4. **Chạy:** `docker compose -f compose.verify.yaml -p <P> exec -T -e CINEMA_DESTRUCTIVE_DB_OK=1 -e CINEMA_VERIFY_SERVER_UUID=<UUID bước 3> app vendor/bin/phpunit -c phpunit.destructive.xml` (cờ `--display-*` như Global Constraints) ⇒ `OK (17 tests, 2388 assertions)` (baseline P2).
  5. **Postcheck:** cùng `<P>`: UUID vẫn bằng UUID bước 3, số bảng = 0.
  6. **Gỡ:** `docker compose -f compose.verify.yaml -p <P> down -v`, chỉ sau khi đối chiếu `<P>` và volume khớp HANDOFF. Cập nhật HANDOFF "đã gỡ".
- [x] **Step 2:** `graphify update .`.
- [x] **Step 3:** Cập nhật docs với số thật; baseline mới (unit 625, feature 36 + N).
- [x] **Step 4 (duyệt Git):** commit `docs: record P3 eloquent models`.  (`ad1bc03`)
- [x] **Step 5:** Codex review toàn nhánh `3f0c593..HEAD` (read-only, skill `code-review`). Opus soạn prompt. (26/11: vòng 1 `CHANGES_REQUESTED`: F1 major pivot UTC; F2–F4 minor docs/rủi ro; 1 nit `shortcut:`. Đã sửa (`UtcPivot`, người dùng duyệt đổi Q-P3-1). Vòng 2 `CHANGES_REQUESTED`: `attach()` nhiều ID không nguyên tử, 2 minor docs. Opus phản biện việc sửa code và ghi quy tắc `attachOrFail()`/`DB::transaction` cho P4+, sửa docs. Vòng 3 **`APPROVED`**, không có finding mới.)
- [x] **Step 6:** xác nhận HANDOFF không còn mục "chờ khôi phục" của Q-P3-6. Không bật `scheduler` trên verify dùng chung (D8). (26/11: không còn; bảng stack ghi "đã khôi phục" ở Task 1 Step 6; verify không có container `scheduler`.)

## Ghi chú cho review Task 2 (từ re-review r5, `APPROVED_WITH_NOTES`)

Không chặn thực thi; writer làm theo, reviewer Task 2 kiểm trên code thật:

1. **Mutant RED hợp lệ** chỉ khi output có đường dẫn mutant **và** đúng ca thất bại ở assertion dự kiến. Exit `97`, lỗi bootstrap, hoặc guard fail vì thiếu UUID là lượt không hợp lệ. Chạy bằng wrapper Compose có `-e CINEMA_VERIFY_SERVER_UUID` như Global Constraints.
2. Với `close-via-laravel-only`: kiểm `$heldPdo->inTransaction()` trước assertion về loại exception.
3. Với `no-reconnect-block`: sau reconnect thật, connection có thể giữ resolver lazy mới. `tearDown` của `GuardedTransactionTest` dọn `$heldPdo` trước, rồi mới xét `getRawPdo()`, và chỉ thao tác khi giá trị là `PDO` (không phải closure/`null`).
4. `close()` bước 2: đặt cả lần đọc `inTransaction()` đầu tiên trong khối bắt lỗi. Lần đọc cuối lỗi ⇒ `RuntimeException` với các lỗi đã thu thập, `previous` = lỗi BEGIN nếu có. Khi PDO đã đóng nhưng bookkeeping Laravel còn lệch (level ≠ 0 hoặc `getRawPdo()` khác) ⇒ `LogicException`.
5. Cổng D8: nếu `ps` lỗi thì cổng chưa đạt. Nếu thấy `scheduler` đang chạy, ghi trạng thái cả hai stack vào HANDOFF trước lệnh `stop` đã duyệt.

## Lịch sử bản sửa

- **r1 (25/11/2026):** review r0 kết luận `CHANGES_REQUESTED` (SOURCE_INSPECTION; xác nhận 24 model PDO, 82 file caller, 25 model, 6 enum khớp schema). Opus đối chiếu source trước khi sửa:
  - **P1** guard DB có thể lệch PDO khi `beginTransaction()` reconnect ⇒ kiểm lại trên PDO đang giữ transaction (Q-P3-5, `ModelTestCase`, `test_guard_checks_transaction_pdo`).
  - **P2** thiếu `payment_transactions.active_booking_id`; predicate `EXTRA` khớp nhầm `DEFAULT_GENERATED` ⇒ dùng `GENERATION_EXPRESSION`, guard cả 2 cột, fixture kiểm cả 2.
  - **P2** fixture đặt `held` trước khi có hold ⇒ đổi thứ tự, đổi trạng thái trong một `save()`.
  - **P2** test PK kép không bắt được việc thiếu `showtime_id` ⇒ thêm dòng (S2,A), kiểm cả `save()` và `refresh()`.
  - **P2** dev stack đọc trạng thái dở dang ⇒ Q-P3-6, dừng dev trước lần ghi đầu, start + smoke sau autoload.

- **r2 (25/11/2026):** re-review r1 kết luận `CHANGES_REQUESTED` (SOURCE_INSPECTION, hash r1 khớp). Trạng thái finding r0: generated và fixture `held` `resolved`; guard, PK kép và dev stack `partially`. Đã sửa:
  - **P2 guard:** `GuardedTransaction::open()` dùng connection đã lưu, rollback trên chính connection đó khi lần kiểm sau `beginTransaction()` sai; `GuardedTransactionTest` cho cả hai ca fail; cấm `reconnect`/`purge`/`setPdo`/`commit`/DDL trong model test (Step 1b); lệnh PHPUnit pin `-e CINEMA_VERIFY_SERVER_UUID`.
  - **P2 Compose:** pin `-f`/`-p`/`--profile`, dùng `ps -a`, chỉ dừng và bật lại service đang chạy; `app` kiểm bằng `running` + HTTP 200 vì không có healthcheck; verify giữ `app`/`db`, dừng `scheduler` nếu đang chạy, không chạy việc đồng thời trong lúc đổi namespace.
  - **P2 `refresh()`:** đổi `seat_id` trên instance trước khi refresh, kiểm SQL và bindings của SELECT; ca `save()` assert mã `1062` và đọc lại 3 dòng.
  - **P2 binding:** sửa `DB::selectOne` của ca microsecond thiếu `[$model->getKey()]`.
  - **P2 độ phủ:** thêm `Room::seats`, `Movie::showtimes`, `Booking::concessions` (fixture concession), `Booking::visitorSession` vào `RelationDataTest`; ghi `ShowtimeSeat::booking` chỉ kiểm ánh xạ; ghi giới hạn API identity của `ShowtimeSeat`.
  - **P3 Task 0:** chấp nhận branch bất kỳ nếu `HEAD` = `main` = commit pin; thêm `.claude/settings.local.json`; tạo nhánh từ commit pin; `~84` → `82`; `rg` có root `.`.

- **r3 (25/11/2026):** re-review r2 `CHANGES_REQUESTED` (hash r2 khớp). PK kép `refresh`/`save`, binding, độ phủ `resolved`; guard, Compose, Task 0 `partially`. Đã sửa:
  - **P2 Task 2 RED:** preflight dùng chung `VerifyDatabaseIdentity::assert()` (thay `assertDatabaseIdentity` chỉ có ở `ModelTestCase`); thêm 2 file `tests/Support/*` và `GuardedTransactionTest` vào danh sách tạo; Step 3 dựng hạ tầng test trước RED; Step 1b rà thêm `disconnect`/`setDefaultConnection`/`unprepared`/`statement(`, liệt kê đúng dòng được phép.
  - **P2 cleanup:** `open()` yêu cầu level 0, trả PDO thực sự giữ transaction; `close()` rollback trực tiếp trên PDO đó nếu connection đã đổi PDO, rồi xác nhận PDO đã đóng; giữ cả lỗi gốc và lỗi cleanup; `ModelTestCase` dùng thuộc tính nullable. Test ghi nhận `inTransaction()` ngay trong callback lần 2, thêm ca level ≠ 0 và ca đổi PDO, mỗi ca có đột biến tương ứng. Việc `setUp` chặn thân test dựa vào hành vi PHPUnit (không chạy test khi `setUp` ném), không viết test riêng ở lớp gọi.
  - **P2 Compose:** `R_dev`/`R_verify` rỗng thì bỏ qua lệnh; tính cả `restarting`; smoke `127.0.0.1:8080`; `scheduler` verify tắt suốt mọi regression của P3, chỉ bật lại ở Task 4 Step 6.
  - **P3 `ShowtimeSeat`:** thêm lần đổi `showtime_id` = S2 cho cả `save()` và `refresh()`; assert hai predicate nối bằng `and`.
  - **P3 khác:** `.claude/settings.local.json` là mục tùy chọn ở Task 0; Architecture ghi ngoại lệ `fk_booking_items_showtime_seat`; thay đổi độ phủ thành quyết định riêng Q-P3-7; rút gọn Q-P3-5/Q-P3-6 về hợp đồng, chi tiết lệnh nằm ở Task.

- **r4 (25/11/2026):** re-review r3 `CHANGES_REQUESTED` (hash r3 khớp). Khóa gốc `ShowtimeSeat`, Task 0/FK/Q-P3-7 `resolved`; bỏ test ở lớp gọi `accepted`; Task 2 RED, cleanup, Compose `partially`. Đã sửa:
  - **P2 cleanup `open()`/`close()`:** đổi cách tiếp cận: chặn reconnect bằng `setReconnector()` ném lỗi, thay cho việc kiểm lại sau `BEGIN`. `beginTransaction()` nằm trong khối try, nên lỗi từ listener sau native `BEGIN` cũng được dọn. Tiền điều kiện từ chối cả PDO đã có transaction khi Laravel báo level 0. `close()` luôn rollback trực tiếp trên PDO sở hữu khi Laravel lệch (gồm `setPdo()` cùng PDO), rồi mới báo vi phạm. Test thay ca `reconnect()` đổi PDO bằng ca reconnect bị chặn, thêm ca listener và ca level lệch; `GuardedTransactionTest` giữ `$heldPdo` để `tearDown` dọn khi ca fail giữa chừng.
  - **P2 Step 1b:** `rg -i` chỉ để tìm điểm đọc, kèm quy tắc đọc; thêm `setReconnector`, `setConnection`, `on(`, `app('db')`, `make('db')`; test binding dùng `$this->connection`.
  - **P2 đột biến:** Step 2b dùng `auto_prepend_file` trỏ tới `storage/framework/mutants/` (gitignore, container đọc được), kiểm file khai báo class trước mỗi lượt, xóa sau khi chạy.
  - **P2 D8:** không bật `scheduler` trên verify dùng chung; thấy chạy thì báo lệch, dừng theo duyệt, không khôi phục; ghi trạng thái vào HANDOFF trước lệnh `stop` đầu tiên; kiểm `scheduler` trước mỗi lượt PHPUnit; khôi phục `worker` kiểm `db`/`mailpit`.
  - **P3 destructive:** thành quyết định Q-P3-8 (miễn, kèm điều kiện hủy miễn trừ kiểm ở Task 1 Step 1).
  - **P3 File Structure:** mô tả đúng vai trò `GuardedTransactionTest`, `ModelTestCase`, thêm thư mục mutant.

- **r5 (25/11/2026):** re-review r4 `CHANGES_REQUESTED` (hash r4 khớp). D8, cleanup listener, `setPdo` cùng PDO, File Structure `resolved`; Step 1b, mutant, Q-P3-8 `partially`; xác nhận `setReconnector()` chặn đủ các đường reconnect tự động (`DatabaseManager::reconnect()` vẫn phải cấm). Đã sửa:
  - **P2 `close()`:** so danh tính bằng `getRawPdo()`; bắt lỗi `rollBack(0)` (kể cả mất kết nối) rồi vẫn rollback trực tiếp PDO sở hữu; hậu điều kiện gồm PDO đóng và level 0; phân biệt `RuntimeException` (cleanup không xác nhận được) và `LogicException` (đã dọn nhưng có vi phạm).
  - **P2 Step 1b:** đọc toàn bộ lời gọi DB/SQL/helper chứ không chỉ hit; regex thêm `DB::build`, `new PDO`, `getPdo()->`, `exec(`, SQL transaction/`SET`.
  - **P2 mutant:** kiểm Reflection trong `prepend.php` cùng tiến trình PHPUnit (bỏ `php -r`); test bắt exception cục bộ để kiểm hậu điều kiện; chỉ xóa thư mục mutant của lượt chạy.
  - **P2 `app/Core`:** cho phép đổi đúng dòng import model trong `AppContext.php`, `SessionManager.php`.
  - **P2 Q-P3-8:** bỏ miễn trừ (sai, vì Task 2 đổi resolver mà destructive dùng qua Artisan); chạy destructive trên disposable mới ở Task 4 Step 1b.
  - **P3 D8:** "Cổng D8" chung trong Global Constraints, gọi trước mọi lượt PHPUnit; Task 1 Step 0 thứ tự đọc → ghi HANDOFF theo từng service → `stop`.

- **r6 (25/11/2026):** re-review r5 `APPROVED_WITH_NOTES` (hash r5 khớp; mọi finding r4 `resolved`). Sửa P2 danh tính disposable: Task 4 Step 1b có precheck project/volume, xác minh env/version/UUID khác shared/DB rỗng trước opt-in, postcheck và `down -v` cùng định danh; làm rõ UUID ghim (shared) và UUID đọc sau xác minh (disposable). 5 ghi chú P3 chuyển vào "Ghi chú cho review Task 2".

## Rủi ro đã ghi nhận

- `UtcMySqlConnection` đổi binding cho mọi query Laravel. Code cũ đi qua `App\Core\Database` (PDO riêng) nên không bị ảnh hưởng; code P1/P2 kiểm ở Task 2 Step 1.
- Đọc chuỗi giờ phụ thuộc định dạng MySQL trả cho `DATETIME(6)` (luôn 6 chữ số). Cột `DATETIME` không phân số sẽ đi đường fallback `Y-m-d H:i:s`.
- `$guarded = []` mở mass assignment toàn bộ cột (trừ cột generated). Đủ an toàn khi chỉ nhận `validated()`; review P4+ phải kiểm caller không đưa `$request->all()` vào model.
- `ShowtimeSeat` không dùng được các API theo identity (`find()`, `delete()`, route model binding, `is()`, `modelKeys()`); xem Q-P3-4. Ngoài ra `ShowtimeSeat` từ chối mọi `increment`/`decrement` (kể cả bản `Each`) bằng `LogicException`, vì Eloquent bỏ `WHERE` khi instance chưa lưu và không đồng bộ khóa gốc khi `$extra` đổi khóa (review Task 3). Đổi giá hay đổi khóa phải đi qua `save()`.
- Mọi model khác: gọi `increment`/`decrement` trên instance **chưa lưu** sẽ cập nhật cả bảng, vì đó là hành vi mặc định của Eloquent. Module P5–P9 chỉ được gọi các hàm này trên instance đã load, hoặc dùng query builder có `WHERE`.
- `Model::asDateTime` đọc chuỗi chỉ có ngày (cột `DATE`) qua parent rồi `->utc()`, nên lùi một ngày. P3 an toàn vì cột `date`/`time` không cast (Global Constraints). Ai thêm cast `date` phải xử lý nhánh `Y-m-d`.
- `Movie::genres()`/`User::roles()` dùng `UtcPivot`, nên `attach()` nhiều ID sẽ gọi `save()` cho từng dòng mà không có transaction. Nếu ID sau lỗi (trùng khóa, FK) thì các liên kết trước vẫn còn. Bản không có custom pivot dùng một `INSERT` nhiều dòng nên nguyên tử. `sync()`/`toggle()` vốn đã gồm nhiều câu lệnh. Hiện không có caller ngoài fixture một ID. **Quy tắc cho P4+** (gán vai trò ở P4, gán thể loại ở P6): mọi thao tác ghi nhiều liên kết pivot phải dùng `attachOrFail()` (Laravel bọc trong transaction) hoặc nằm trong `DB::transaction`, theo AGENTS 3.2. Review toàn nhánh, re-review vòng 2.
- Mọi pivot mới, hoặc mọi lớp kế thừa thẳng Eloquent Model hay `Pivot` mà không qua `App\Models\Model`, **phải** dùng trait `UsesUtcDatetimes` và `$dateFormat = 'Y-m-d H:i:s.u'`. Nếu không, `DATETIME(6)` sẽ bị đọc theo giờ app và mất micro giây (review toàn nhánh F1).
- Các cột trạng thái (`bookings.status`, …) dùng collation `utf8mb4_0900_ai_ci`, nên `CHECK IN (...)` không phân biệt hoa thường. Một giá trị như `CONFIRMED` vẫn qua CHECK, nhưng cast enum sẽ ném `ValueError` khi đọc. Trước khi port từng module ở P5–P9, phải kiểm dữ liệu thật của các cột cast enum bằng phép so phân biệt hoa thường (ví dụ `WHERE BINARY status NOT IN (...)`). Chưa kiểm ở P3 (review toàn nhánh F4).
- Các quan hệ liệt kê ở Task 4 chỉ được kiểm ánh xạ (FK/cột/bảng), chưa chạy truy vấn thật; module port ở P4–P9 sẽ có test riêng.
- Bật `Model::preventSilentlyDiscardingAttributes()` sau này sẽ làm `create()` có cột generated ném `MassAssignmentException` thay vì bỏ qua im lặng; `RelationDataTest` sẽ đỏ, đây là tín hiệu cần sửa caller.
- `setReconnector()` chặn reconnect chỉ trên connection của từng test (app dựng lại mỗi test); nếu sau này test dùng chung app giữa các ca, phải khôi phục reconnector trong `close()`.
- Feature suite giờ phụ thuộc DB verify. Stack dừng ⇒ test model đỏ ở guard (không phải skipped).

## Không làm trong P3

- Không đổi service/controller/view sang Eloquent (P4–P9). Không xóa model PDO (P11).
- Không `Authenticatable` cho `User`, không Gate/Policy (P4). Không optimistic lock theo `version`, không `lockForUpdate()` (P7).
- Không model cho `auth_rate_limits`, `outbox_messages`, `schema_migrations`, bảng framework. Không enum cho các cột trạng thái ngoài Q-P3-2.
- Không factory/seeder mới.
