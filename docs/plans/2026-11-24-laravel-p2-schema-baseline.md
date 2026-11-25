# P2 — Schema baseline, bảng framework, seeder Laravel — Implementation Plan

> **Cho agent thực thi:** AGENTS.md mục 6.2 (Claude Code/Sol writer, Codex review read-only). Nhánh `feature/laravel-p2-schema` tách từ `main` = `04c27e7`. Mọi lệnh Docker/Composer/PHPUnit/DB/Git cần người dùng duyệt **trong lượt**. Steps dùng checkbox (`- [ ]`).
> **Trạng thái: ĐÃ ĐÓNG (25/11/2026).** Review toàn branch `04c27e7..583dd7c` qua 2 batch sửa; re-review lần 2 `APPROVED`. Nợ còn lại nằm ở "Rủi ro đã ghi nhận". Disposable `cbp2disposable20261125` đã gỡ.
> r1 (24/11/2026). Q-P2-1…Q-P2-5 **ĐÃ DUYỆT** theo cột "Đề xuất". Cách thực thi: **subagent-driven** theo quy trình của dự án. Mỗi task (T1–T3) do một phiên Codex writer làm theo prompt Opus soạn, sau đó một phiên Codex **khác** review read-only rồi mới sang task kế. T0 và T4 do Opus chạy. Cuối batch có review toàn nhánh. Lệnh runtime/Git vẫn duyệt trong lượt.

**Goal:** DB tạo mới bằng `php artisan migrate` có schema giống hệt DB tạo bằng `bin/migrate.php up`, cộng thêm các bảng framework. DB đang có dữ liệu (dev, verify dùng chung) được đánh dấu baseline mà không chạy lại DDL cũ và không mất dữ liệu. Seeder Laravel cho ra đúng dữ liệu của `bin/seed.php seed`.

**Architecture:**
- Baseline 001–009 nằm ở `database/schema/mysql-schema.sql`, tạo bằng `schema:dump` từ DB **sạch** trên một disposable verify stack. Khi DB chưa có migration nào, Laravel tự nạp file này.
- Một migration đánh dấu `…_legacy_baseline_001_009` có sẵn trong dump. DB cũ nhận dòng này qua lệnh `cinema:baseline-mark`.
- Bảng framework là migration PHP chạy sau baseline.
- Guard chặn `artisan migrate` trên DB có dữ liệu mà chưa đánh dấu. Lý do: dump của `mysqldump` có `DROP TABLE IF EXISTS`, nên nếu Laravel nạp dump lên DB cũ thì toàn bộ dữ liệu bị xóa.

**Tech Stack:** Laravel 13.43.0 (đã pin ở P1), MySQL 8.4.11, client trong image `app` là **MariaDB 11.8** (`mysql`/`mysqldump` từ `default-mysql-client`), PHPUnit 10.5.

**Spec:** `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` (mục P2, Global Constraints, E6); `docs/requirements.md` Q19.

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Hệ quả |
|---|---|---|---|
| Q-P2-1 | Test so schema, đánh dấu baseline và seeder đều cần DB rỗng. DB `cinema_booking_test` của verify stack dùng chung đang có fixture | Chạy các test đó trong **suite destructive** (`tests/Integration/Destructive/`, `phpunit.destructive.xml`) trên một **disposable verify stack** mới, `-p cbp2disposable20261124`, `up -d` không `--build`, teardown `down -v` **chỉ project này** | Lệch roadmap: không đặt ở `tests/Feature/Database/`. Dựng và teardown stack cần duyệt riêng. Đây cũng là lần đầu có baseline destructive xanh |
| Q-P2-2 | Chặn lệnh artisan làm mất dữ liệu | (a) `migrate` (kể cả `--pretend`) bị từ chối khi DB có ≥1 table/view nhưng bảng `migrations` thiếu hoặc rỗng. (b) `DB::prohibitDestructiveCommands()` cho `migrate:fresh/refresh/reset/rollback` và `db:wipe`, **trừ khi** `CINEMA_VERIFY_STACK=1` và `CINEMA_DESTRUCTIVE_DB_OK=1`. (c) `schema:dump --prune` luôn bị từ chối, vì lệnh này xóa cả thư mục `database/migrations/`, kể cả 18 file `.sql` cũ | Không có `migrate:rollback` cho bảng framework trên dev. Muốn gỡ thì viết migration mới |
| Q-P2-3 | DB tạo bằng Laravel có `schema_migrations` rỗng, nên `bin/migrate.php`, `Wave1Test` và `FreshDatabaseTest` sẽ coi DB này là chưa migrate | Listener `SchemaDumped` nối thêm 9 dòng `schema_migrations` (version, applied_at, checksum) vào cuối dump | Hai công cụ thấy cùng một trạng thái tới P11 |
| Q-P2-4 | Phạm vi seeder | `RoleSeeder` và `DevCatalogSeeder` port **đúng phạm vi** `bin/seed.php seed` (`run()` của `seed_runner.php`: roles, cinema, seat types, 2 phòng, ghế, phim, thể loại, movie_genres), dùng query builder. `runWave2`/`runWave3` vẫn là fixture của test trong `seed_runner.php` cho tới khi module tương ứng được port. `bin/seed.php` và `verify_run.sh` giữ bước seed cũ tới P11 | Tạm có 2 bản seed. Test tương đương (Task 3) chặn hai bản lệch nhau |
| Q-P2-5 | Ghi lên DB đang dùng | Task 4: (1) verify dùng chung `cinema_booking_test` (uuid `ac980b57-…`); (2) dev `cinema_booking`, **sau khi** `mysqldump` dữ liệu dev ra `storage/backup/` (`.gitignore` dòng 61; `storage/backups/` **không** bị ignore). Thứ tự mỗi DB: `cinema:baseline-mark` rồi `migrate` | Mỗi DB duyệt riêng một lần |

## Global Constraints

- Không đổi bảng, cột hay constraint nghiệp vụ. Chỉ **thêm** `migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`. Các bảng framework dùng schema mặc định của Laravel; đây là ngoại lệ có chủ đích với AGENTS 3.4 (`id` + `created_at`/`updated_at`), roadmap đã cho phép.
- Charset/collation do `config/database.php` đặt: `utf8mb4` / `utf8mb4_0900_ai_ci`. Bảng framework phải ra `ENGINE=InnoDB` và đúng collation đó.
- `sessions.user_id`: kiểu khớp `users.id`, nullable, có index, **không** FK (giống mặc định Laravel).
- `database/schema/mysql-schema.sql` chỉ được sinh trên disposable stack, ngay sau `bin/migrate.php up` → `cinema:baseline-mark` → `migrate`. Không chứa `DEFINER`, `TRIGGER`, `AUTO_INCREMENT=` hay bảng test (`f1d_sentinel`, `p2_*`). Lưu dạng LF (`.gitattributes`).
- `config/database.php` `connections.mysql.options` đặt `Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false` (Task 2, người dùng duyệt 24/11/2026). Client MariaDB 11.8 mặc định kiểm chứng chỉ, MySQL 8.4 dùng chứng chỉ tự ký, nên `mysqldump`/`mysql` của Laravel báo `ERROR 2026` (bằng chứng: RED batch sửa Task 1). `MySqlSchemaState::connectionString()` (dòng 134–139) khi đó thêm `--ssl=off`, tương đương `skip-ssl` của `bin/lib/sql_client.php` (dòng 56–90). PDO hiện không dùng TLS nên hành vi app giữ nguyên. Kèm dòng `shortcut:` trong code: bật lại TLS kèm CA khi DB ra khỏi network nội bộ.
- Không `config:cache`/`optimize` (F3 của P1). Không `docker compose down -v` ngoài project disposable của Q-P2-1.
- Seeder giữ guard của `bin/seed.php`: `CINEMA_APP_ENV` ∈ {`dev`, `test`}, `SELECT DATABASE()` = `cinema_booking_test`, từ chối các DB trong danh sách cấm. Seeder chỉ chèn khi natural key chưa có. Không `insertOrIgnore`, không `upsert`, không đổi dòng đã có. Timestamp lấy từ `UTC_TIMESTAMP(6)`. Toàn bộ seed chạy trong một transaction.
- Mỗi lệnh PHPUnit dùng `--display-skipped --display-warnings --display-deprecations --display-incomplete`. Destructive chạy với env `CINEMA_DESTRUCTIVE_DB_OK=1` và `CINEMA_VERIFY_SERVER_UUID=<uuid của disposable>`.

## Review Focus

1. **Nạp dump lên DB có dữ liệu.** `artisan migrate` trên DB cũ chưa đánh dấu phải dừng trước mọi DDL và trước khi nạp dump, rồi gợi ý `cinema:baseline-mark`, kể cả khi có `--graceful`. Trước khi từ chối, guard chỉ chạy truy vấn đọc: metadata của repository `migrations`, lịch sử migration và `SHOW FULL TABLES`. Dữ liệu còn nguyên. Test: `test_graceful_migrate_still_fails_on_refusal`. Test: `BaselineTest::test_existing_db_marks_baseline_without_rerun` (pha refuse).
2. **Dump sinh từ DB bẩn hoặc lệch client.** Bảng thừa, trigger fixture, `AUTO_INCREMENT`, dòng sandbox của MariaDB, `DEFINER`. Test: `test_fresh_migrate_equals_legacy_schema` so đúng tập bảng và từng `SHOW CREATE TABLE`; Task 2 Step 5 grep dump.
3. **Hai công cụ migrate lệch nhau.** Trên DB do Laravel tạo, `bin/migrate.php status` phải báo 9 applied, không `pending`, không `MISMATCH`. Test: `test_fresh_migrate_equals_legacy_schema`.
4. **`schema:dump --prune` xóa `database/migrations/`.** Không chạy thật trong test, vì guard hỏng thì lệnh sẽ xóa file trong repo qua bind mount. Test: `MigrationGuardTest::test_dump_with_prune_refused` (unit), `MigrationWiringTest::test_migrate_and_dump_commands_are_guarded` và `test_dump_prune_refused_on_direct_run`.
5. **Seeder lệch bản cũ hoặc không idempotent:** thiếu hay thừa dòng, `updated_at` bị đổi ở lần chạy hai, lỗi bị nuốt. Test: `SeederTest::test_seeders_idempotent_twice`, `test_laravel_seed_matches_legacy_seed`.

---

## File Structure

| File | Trách nhiệm |
|---|---|
| `app/Database/MigrationGuard.php` | Quyết định thuần `refusal(...)`. `GuardedMigrateCommand::prepareDatabase()` và `GuardedDumpCommand::handle()` gọi hàm này. Listener `CommandStarting` ban đầu đã bỏ, xem Task 1 |
| `app/Console/Commands/Guarded{Migrate,Dump}Command.php` | Thay `MigrateCommand`/`DumpCommand` của Laravel qua `extend` và `alias` trong `AppServiceProvider` |
| `app/Support/LaravelOverrideProbe.php` | Phát hiện config cache, bootstrap `.laravel/`, file dotenv cùng các biến thể `.*` và `.<APP_ENV>`. `verify_run.sh` và guard destructive dùng chung `forApplication()` |
| `app/Database/MigrationRefusedException.php` | Exception của guard |
| `app/Database/LegacyBaseline.php` | Hằng `MARKER`, đọc version + checksum từ file `.up.sql`, so với `schema_migrations` |
| `app/Database/AppendLegacyMigrationRows.php` | Listener `SchemaDumped`: nối INSERT `schema_migrations` vào dump |
| `app/Console/Commands/MarkLegacyBaseline.php` | `cinema:baseline-mark` |
| `app/Providers/AppServiceProvider.php` | Đăng ký listener, `prohibitDestructiveCommands` |
| `database/migrations/2026_11_24_000000_legacy_baseline_001_009.php` | Marker, `up()`/`down()` luôn ném lỗi |
| `database/migrations/2026_11_24_00000{1,2,3}_create_{sessions,cache,jobs}_table.php` | Bảng framework (sinh từ `make:*-table` rồi đổi tên) |
| `database/schema/mysql-schema.sql` | Baseline (sinh, không viết tay) |
| `database/seeders/{DatabaseSeeder,RoleSeeder,DevCatalogSeeder,SeedGuard}.php` | Seeder Laravel |
| `composer.json` | Thêm autoload `"Database\\Seeders\\": "database/seeders/"` |
| `tests/Support/DestructiveDatabaseTrait.php` | Guard, reset, `tables()`, `cli()`, `showCreate()`: tách ra từ `FreshDatabaseTest`, giữ nguyên logic |
| `tests/Integration/Destructive/{BaselineTest,SeederTest}.php` | Test destructive mới |
| `tests/Unit/Database/{MigrationGuardTest,LegacyBaselineTest,SeedGuardTest}.php` | Unit test |
| `tests/Feature/Database/MigrationWiringTest.php` | Listener đã đăng ký (không ghi DB) |
| `tests/Integration/Database/Wave4Test.php` | Tổng 30 bảng tính **sau khi trừ** bảng framework |
| `scripts/verify_run.sh` | Thêm `cinema:baseline-mark` + `artisan migrate` sau `bin/migrate.php up` |

---

### Task 0: Precheck và disposable stack

**Files:** không đổi file (trừ khi Step 4 đỏ, xem dưới).

- [x] **Step 1:** `git status --short` chỉ có 9 file untracked legacy (cộng plan này); HEAD = `04c27e7` hoặc commit docs mới hơn trên `feature/laravel-p2-schema`.
- [x] **Step 2 (duyệt Docker):** `docker compose -f compose.verify.yaml -p cbp2disposable20261124 up -d --wait db app`. Chạy được khi image `cinema_booking_app:dev` đã có. Không `--build`, không `--profile`.
- [x] **Step 3 (duyệt DB):** lấy `SELECT @@server_uuid, DATABASE(), VERSION()` qua `app`. Kỳ vọng `cinema_booking_test`, `8.4.11`, uuid **khác** `ac980b57-…`. Ghi uuid vào HANDOFF.
- [x] **Step 4 (duyệt PHPUnit):** `vendor/bin/phpunit -c phpunit.destructive.xml` với env opt-in. Kỳ vọng xanh 3/3. Dự đoán trước: `FreshDatabaseTest::MIGRATION_COUNT = 8` có từ trước khi thêm 009, nên có thể fail `8 !== 9`. Nếu đúng vậy, sửa hằng thành 9 ngay trong Task 1 (đi cùng bước tách trait), chạy lại, ghi output thật. Lỗi khác thì dừng, chẩn đoán (`diagnosing-bugs`).
- [x] **Step 5:** `docker compose … exec app mysqldump --version` ra MariaDB 11.8. Ghi lại.
- **Kết quả (24/11/2026):** uuid `392bba67-e7c1-11f1-9245-7252fdef6545`; destructive `Tests: 3, Assertions: 29, Failures: 1.` (`9 is identical to 8`, đúng dự đoán Step 4); `mysqldump from 11.8.6-MariaDB, client 10.19`. Chi tiết: HANDOFF Phiên 79.

### Task 1: Guard, marker và `cinema:baseline-mark`

**Files:** Create `app/Database/{MigrationGuard,MigrationRefusedException,LegacyBaseline}.php`, `app/Console/Commands/MarkLegacyBaseline.php`, `database/migrations/2026_11_24_000000_legacy_baseline_001_009.php`, `tests/Support/DestructiveDatabaseTrait.php`, `tests/Unit/Database/{MigrationGuardTest,LegacyBaselineTest}.php`, `tests/Feature/Database/MigrationWiringTest.php`, `tests/Integration/Destructive/BaselineTest.php` (3 test dưới). Modify `app/Providers/AppServiceProvider.php`, `tests/Integration/Destructive/FreshDatabaseTest.php` (dùng trait, assertion giữ nguyên).

**Interfaces — Produces:**
- `MigrationGuard::refusal(string $command, bool $prune, bool $hasRunAnyMigrations, int $objectCount): ?string`: trả lý do từ chối, hoặc `null` nếu cho chạy.
  - `migrate` + `!$hasRunAnyMigrations` + `$objectCount > 0` → lý do chứa `cinema:baseline-mark`.
  - `schema:dump` + `$prune` → lý do chứa `--prune`.
  - Mọi trường hợp khác → `null`.
- `MigrationGuard::handle(Illuminate\Console\Events\CommandStarting $e): void`: chỉ đọc DB khi command là `migrate` (đếm `SHOW FULL TABLES`, gọi `Migrator::hasRunAnyMigrations()`); ném `MigrationRefusedException`.
- `LegacyBaseline::MARKER = '2026_11_24_000000_legacy_baseline_001_009'`.
- `LegacyBaseline::expectedVersions(string $dir): array<string,string>`: version ⇒ sha256 của `.up.sql`, cùng regex và cách tính với `bin/migrate.php discoverMigrations()`/`checksumOfFile()`.
- `LegacyBaseline::mismatch(array $expected, array $applied): ?string`: `null` khi hai tập version bằng nhau và checksum khớp từng version.
- `cinema:baseline-mark {--force}` (ConfirmableTrait):
  - exit 0 khi vừa đánh dấu, hoặc khi đã có dòng `MARKER` (in `already marked`).
  - exit 1 và **không ghi gì** khi: `schema_migrations` thiếu; `mismatch()` khác `null`; bảng `migrations` có dòng nhưng không có `MARKER`.
  - Khi đánh dấu: tạo repository nếu thiếu, ghi `MARKER` batch 1.
- `AppServiceProvider::boot()`: `Event::listen(CommandStarting::class, [MigrationGuard::class, 'handle'])`; `DB::prohibitDestructiveCommands(!(getenv('CINEMA_VERIFY_STACK') === '1' && getenv('CINEMA_DESTRUCTIVE_DB_OK') === '1'))`.
- **Bản đã làm (sau 2 batch sửa theo review, 24/11/2026), thay hai dòng listener/`handle` ở trên:**
  - Listener `CommandStarting` và `MigrationGuard::handle` **bị bỏ**, vì lệnh gọi lồng (`$this->call`, ví dụ `install:api`, `migrate:fresh`) không phát sự kiện này.
  - `app/Console/Commands/GuardedMigrateCommand.php` override `prepareDatabase()`: guard chạy trước `migrate:install` và áp cho cả `--pretend`. Khi đếm object, trừ đúng một `BASE TABLE` tên repository.
  - `app/Console/Commands/GuardedDumpCommand.php` từ chối `--prune` trước mọi thao tác DB/file.
  - Cả hai gắn qua `$this->app->extend(...)` + `alias` trong `AppServiceProvider::register()`.
  - `LegacyBaseline::VERSIONS` cố định 9 version.
  - `cinema:baseline-mark` validate, `createRepository()`, rồi transaction `FOR UPDATE` validate lại và ghi marker.
  - **Ngoại lệ N2 (đã duyệt):** nếu `schema_migrations` đổi giữa hai lần đọc, lệnh trả exit 1 nhưng có thể để lại bảng `migrations` rỗng (DDL không rollback được). Vô hại: guard vẫn từ chối DB legacy, chạy lại mark đi tiếp được.
- Marker migration: `up()` ném `RuntimeException`, thông điệp chứa `database/schema/mysql-schema.sql` và `cinema:baseline-mark`; `down()` ném `RuntimeException`.

- [x] **Step 1: Viết test fail.**
  - Unit `MigrationGuardTest`:
    - `test_migrate_refused_on_unmarked_non_empty_db` (`refusal('migrate', false, false, 30)` chứa `cinema:baseline-mark`)
    - `test_migrate_allowed_on_empty_db` (`…, false, 0` → `null`)
    - `test_migrate_allowed_after_marking` (`…, true, 37` → `null`)
    - `test_dump_with_prune_refused`
    - `test_dump_without_prune_allowed`
  - Unit `LegacyBaselineTest`:
    - `test_expected_versions_are_nine_with_sha256` (key đầu `2026_10_17_001_init_identity_catalog`, giá trị khớp `hash_file`)
    - `test_mismatch_null_when_equal`
    - `test_mismatch_on_missing_version`
    - `test_mismatch_on_checksum`
    - `test_mismatch_on_extra_version`
  - ~~Feature `MigrationWiringTest::test_command_starting_listener_registered`~~. Bỏ cùng listener. Thay bằng `test_migrate_and_dump_commands_are_guarded`, kiểm binding của hai command.
  - Destructive `BaselineTest`:
    - `test_existing_db_marks_baseline_without_rerun`, phần 1 (refuse). Sau `bin/migrate.php up`, chèn sentinel `cinemas.code='P2-SENTINEL'`. Chạy `php artisan migrate --no-interaction` → exit ≠ 0, output chứa `cinema:baseline-mark`. Bảng `migrations` không có hoặc rỗng, tập bảng không đổi, sentinel còn. Sau đó `cinema:baseline-mark` → exit 0. Gọi lần hai → exit 0, có `already marked`. Bảng `migrations` = đúng 1 dòng `MARKER`, batch 1.
    - `test_mark_refuses_incomplete_or_tampered_legacy`: (a) `bin/migrate.php up --to=2026_11_04_008_idempotency_lease_token` rồi mark → exit 1, bảng `migrations` không tồn tại. (b) Reset, `up` đủ, `UPDATE schema_migrations SET checksum=REPEAT('0',64)` một dòng, mark → exit 1, bảng `migrations` không tồn tại.
    - `test_destructive_artisan_commands_prohibited_without_opt_in`: `up` + sentinel. Với `CINEMA_DESTRUCTIVE_DB_OK=''`, chạy lần lượt `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` (`--force`) → mỗi lệnh exit ≠ 0, sentinel còn, tập bảng không đổi.
- [x] **Step 2 (duyệt PHPUnit):** chạy các test mới. Kỳ vọng đỏ vì chưa có class (unit, feature) hoặc exit/assert sai (destructive). Dán output.
- [x] **Step 3:** implement theo Interfaces, tách `DestructiveDatabaseTrait` từ `FreshDatabaseTest` (giữ nguyên thứ tự guard → empty → ownership, logic reset, `fail` không `skip`). Thêm `showCreate(string $table): string` (bỏ `AUTO_INCREMENT=\d+`) và `legacySnapshot(): array<string,string>`.
- [x] **Step 4 (duyệt PHPUnit):** test mới xanh. Unit = 596 + số test mới. Feature = 29 + 1. Destructive xanh toàn bộ (gồm `FreshDatabaseTest` 3/3). Dán output.
- [x] **Step 5 (duyệt Git):** commit `feat(db): guard artisan migrate and mark legacy baseline` (`709189e`).
- **Kết quả (24/11/2026):** review `CHANGES_REQUESTED` (P1 blocker) → batch sửa 1 → re-review `CHANGES_REQUESTED` (N1, N2) → batch sửa 2 → re-review lần 2 **APPROVED** (N3 comment đã sửa). GREEN cuối: destructive `OK (9 tests, 157 assertions)`, unit 607/1501, feature 31/104. Chi tiết: HANDOFF.

### Task 2: Bảng framework và schema dump

**Files:** Create 3 migration framework, `database/schema/mysql-schema.sql`, `app/Database/AppendLegacyMigrationRows.php`, `tests/Feature/Database/SchemaClientTlsTest.php`. Modify `config/database.php` (option SSL, Global Constraints), `AppServiceProvider.php` (listener `SchemaDumped`), `BaselineTest.php` (+1 test, mở rộng test của Task 1), `tests/Integration/Database/Wave4Test.php`, `scripts/verify_run.sh`.

**Interfaces:**
- Consumes `LegacyBaseline::MARKER`, `cinema:baseline-mark` (Task 1).
- Produces: `FRAMEWORK_TABLES = ['cache','cache_locks','failed_jobs','job_batches','jobs','migrations','sessions']` (hằng trong `DestructiveDatabaseTrait` và `Wave4Test`). `AppendLegacyMigrationRows::handle(SchemaDumped $e): void`: nếu có `schema_migrations` thì nối mỗi dòng thành một `INSERT INTO \`schema_migrations\` (\`version\`,\`applied_at\`,\`checksum\`) VALUES (…);`, giá trị qua `PDO::quote`, sắp theo version.

- [x] **Step 1: Viết test fail.**
  - `BaselineTest::test_fresh_migrate_equals_legacy_schema`:
    1. Chạy `bin/migrate.php up` rồi lấy `legacySnapshot()` (tên bảng ⇒ `showCreate`) và các dòng `schema_migrations` (version, checksum).
    2. Reset DB, chạy `php artisan migrate --no-interaction` → exit 0.
    3. Tập bảng trừ `FRAMEWORK_TABLES` bằng tập bảng legacy. Mỗi `showCreate` bằng nhau.
    4. `FRAMEWORK_TABLES` đều có, mỗi bảng `ENGINE=InnoDB` và `COLLATE=utf8mb4_0900_ai_ci`.
    5. `migrations` = `MARKER` batch 1 cùng 3 migration framework batch 2, đúng tên file.
    6. Dòng `schema_migrations` bằng bước 1.
    7. `bin/migrate.php status` exit 0, output có `9 applied`, không có `pending` hay `MISMATCH`.
  - Mở rộng `test_existing_db_marks_baseline_without_rerun`, phần 2: sau khi mark, chạy `artisan migrate` → exit 0. `legacySnapshot()` bằng trước khi mark, sentinel còn, `FRAMEWORK_TABLES` có, `migrations` = marker cùng 3 dòng framework.
  - `test_marker_migration_refuses_without_schema_dump`: trên DB rỗng, `php artisan migrate --schema-path=/nonexistent/x.sql` → exit ≠ 0, output chứa `mysql-schema.sql`, không có bảng legacy nào.
  - Sửa `Wave4Test::testWave4TablesAreSubsetAndTotalIs29`: `assertCount(30, array_diff($actual, FRAMEWORK_TABLES))`, đồng thời `FRAMEWORK_TABLES` phải có đủ hoặc không có bảng nào. Giữ nguyên thông điệp và các assertion khác.
  - `SchemaClientTlsTest`:
    - `test_mysql_connection_disables_client_cert_verification`: `config('database.connections.mysql.options')[Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT]` đúng `false`.
    - `test_pdo_connection_still_works`: `DB::select('SELECT 1')` chạy được; `SHOW SESSION STATUS LIKE 'Ssl_cipher'` vẫn rỗng.
- [x] **Step 2 (duyệt PHPUnit):** test đỏ (chưa có dump, bảng framework hoặc option SSL). Dán output.
- [x] **Step 3 (duyệt Docker exec):** trên disposable, chạy `php artisan make:session-table`, `make:cache-table`, `make:queue-table`, `make:queue-batches-table`, `make:queue-failed-table`. Đổi tên file thành `000001` (sessions), `000002` (cache + cache_locks), `000003` (jobs + job_batches + failed_jobs; gộp 3 stub, giữ nguyên cột). Chỉnh `sessions.user_id` theo Global Constraints. Thêm listener `SchemaDumped`.
- [x] **Step 4 (duyệt Docker/DB):** trước tiên chạy thử `artisan schema:dump --path=/tmp/p2-probe.sql` để xác nhận client kết nối được (không lỗi 2026), rồi xóa file thử. Sau đó trên disposable với DB rỗng, chạy `bin/migrate.php up` → `artisan cinema:baseline-mark` → `artisan migrate` → `artisan schema:dump` (không `--prune`). File được ghi vào repo qua bind mount.
- [x] **Step 5:** kiểm dump:
  - `grep -cE 'DEFINER|TRIGGER|AUTO_INCREMENT=|f1d_sentinel|p2_'` = 0.
  - `grep -c '^CREATE TABLE'` = 37 (29 + `schema_migrations` + 7 bảng framework).
  - Có 9 INSERT `schema_migrations` và 4 INSERT `migrations`.
  - File là LF.
  - Ghi SHA-256 vào HANDOFF.
- [x] **Step 6:** sửa `verify_run.sh`, thêm sau `bin/migrate.php up`: `php artisan cinema:baseline-mark --no-interaction` rồi `php artisan migrate --no-interaction`. Comment giải thích vì sao phải đánh dấu trước.
- [x] **Step 7 (duyệt PHPUnit):** destructive xanh, unit/feature bằng Task 1. `Wave4Test` **chưa** chạy trên DB dùng chung (Task 4). Dán output.
- [x] **Step 8 (duyệt Git):** commit `feat(db): laravel schema baseline and framework tables` (`8d00583`).
- **Bản đã làm (24/11/2026):**
  - 3 migration chép từ stub vendor (không chạy `make:*-table`). `sessions.user_id` giữ nguyên như stub. Bỏ `test_marker_migration_refuses_without_schema_dump` (trùng Task 1). Thêm bước `db:wipe` có opt-in sau khi sinh dump.
  - Review P1 (major): Laravel ghi file đích **trước** khi phát `SchemaDumped`, nên `GuardedDumpCommand` override `path()` để ghi qua `<đích>.tmp-<hex>` cùng thư mục, listener thành công thì mới `rename`, lỗi thì xóa file tạm. Test `SchemaDumpAtomicTest`. Giới hạn (`shortcut:`): rename lỗi vẫn in "dumped successfully" trước lỗi, exit khác 0.
  - Review S1/S2/S3 (minor): `verify_run.sh` hỏi thẳng Laravel, trước mọi lệnh DB, xem có config cache (`file_exists(getCachedConfigPath())`) hay file dotenv (`environmentFilePath()`, `.*`, `.APP_ENV`) không; có thì từ chối.
  - Kết quả cuối: destructive `OK (10 tests, 324 assertions)`, feature 33/107, unit 607/1501. Hash `mysql-schema.sql` `c3a5166c…42d1`. Không re-review lần 4 (người dùng chọn), kiểm lại ở Task 4 Step 6.

### Task 3: Seeder Laravel

**Files:** Create `database/seeders/{DatabaseSeeder,RoleSeeder,DevCatalogSeeder,SeedGuard}.php`, `tests/Unit/Database/SeedGuardTest.php`, `tests/Integration/Destructive/SeederTest.php`. Modify `composer.json` (autoload), sau đó `composer dump-autoload` trong container (duyệt).

**Interfaces:**
- `SeedGuard::assert(Illuminate\Database\ConnectionInterface $db, string $appEnv): void` ném `RuntimeException` với cùng điều kiện và cùng thông điệp tiếng Anh như `assertSeedGuard()` trong `bin/seed.php` (env ∈ `dev|test`, DB không nằm trong danh sách cấm, `DATABASE()` = `cinema_booking_test`, đủ 8 bảng). Cả `RoleSeeder::run()` và `DevCatalogSeeder::run()` gọi guard này **trước** mọi ghi DB, để `--class=` không vượt qua được guard.
- `SeedGuard::assertEnv(string $appEnv): void` là bước kiểm env của `assert()`, không cần connection.
- `DatabaseSeeder::run()`: gọi `SeedGuard::assertEnv(...)` **trước**, rồi `DB::transaction(fn () => $this->call([RoleSeeder::class, DevCatalogSeeder::class]))`. Thứ tự này đảm bảo env sai bị từ chối trước khi mở kết nối DB.
- Giá trị fixture **chép đúng** từ `database/seeds/dev/seed_runner.php`: `seedRoles` (132–151), `seedCinema` (153–171), `seedSeatTypes`, `seedRoom` (R1 8×10, R2 6×8), `seedSeatsR1` (80 ghế), `seedSeatsR2` (46 ghế, 1 ghế `is_active=0`), `seedMoviesAndGenres` (295–330), `seedMovieGenres`. Natural key: `roles.code`, `cinemas.code`, `seat_types.code`, `rooms(cinema_id, code)`, `seats(room_id, row_index, col_index)` (như legacy, `code` là giá trị chèn), `movies.slug`, `genres.name`, `movie_genres(movie_id, genre_id)`.

- [x] **Step 1: Viết test fail.**
  - Unit `SeedGuardTest`:
    - `test_refuses_env_production` (thông điệp chứa `must be one of dev|test`)
    - `test_refuses_wrong_actual_database` (fake connection, `DATABASE()` trả `cinema_booking`)
    - `test_refuses_missing_tables`
    - `test_passes_on_test_db`
  - Destructive `SeederTest`. Mỗi test lấy `snapshot()` trên 8 bảng: bỏ `id`, FK đổi thành natural key của bảng cha, sắp theo natural key; riêng `created_at`/`updated_at` lấy ở một snapshot riêng.
    - `test_seeders_idempotent_twice`: `artisan migrate` → `db:seed` → đếm roles 3, cinemas 1, rooms 2, seats 126, movies 3, genres 3, seat_types và movie_genres bằng số dòng mà `bin/seed.php` sinh ra. Chạy `db:seed` lần hai: cả snapshot dữ liệu lẫn snapshot timestamp không đổi.
    - `test_laravel_seed_matches_legacy_seed`:
      1. `bin/migrate.php up` → `bin/seed.php seed` → lấy snapshot L.
      2. `cinema:baseline-mark` → `migrate` → `db:seed`: snapshot vẫn bằng L, timestamp không đổi.
      3. Reset → `artisan migrate` → `db:seed`: snapshot bằng L.
    - `test_seed_guard_refuses_production_env`: với `CINEMA_APP_ENV=production`, chạy ba đường `db:seed --force`, `--class='Database\Seeders\RoleSeeder'` và `--class='Database\Seeders\DevCatalogSeeder'`. Cả ba exit ≠ 0, output có `must be one of dev|test`, và cả 8 bảng rỗng sau mỗi lần.
- [x] **Step 2 (duyệt PHPUnit):** đỏ. Dán output.
- [x] **Step 3:** implement. Sửa `composer.json`, chạy `composer dump-autoload` (duyệt).
- [x] **Step 4 (duyệt PHPUnit):** xanh. Destructive toàn bộ xanh, unit = Task 1 + 4. Dán output.
- [x] **Step 5 (duyệt Git):** commit `feat(db): laravel seeders for dev catalog` (`37f5b32`).
- **Bản đã làm (25/11/2026):**
  - Unit `SeedGuardTest` có 7 ca: 5 ca cho `assert()`, trong đó thêm ca từ chối tên DB cấu hình bị cấm; 2 ca cho `assertEnv()`. Test dùng mock PHPUnit vì `vendor/` không có Mockery.
  - Mỗi seeder con có transaction riêng, nên gọi bằng `--class` cũng rollback trọn vẹn.
  - Review lần 1 `CHANGES_REQUESTED`:
    - F1 major: dò ghế theo `code` thì rollback khi phòng có ghế do admin sinh (`A1`). Đã đổi sang dò theo tọa độ như legacy.
    - F2a minor: `DatabaseSeeder` mở kết nối trước khi kiểm env. Đã thêm `assertEnv()` gọi trước transaction.
    - F2b: chuẩn hóa thông điệp lỗi kết nối. Bác, ghi vào "Rủi ro đã ghi nhận".
    - Kèm 2 nit và một test làm chặt (`--class=DevCatalogSeeder`, 8 bảng).
  - Destructive `SeederTest` thêm `test_seed_keeps_existing_seat_at_fixture_coordinates` và `test_seed_refuses_env_before_connecting`. Ca thứ hai gọi `runProcess` trực tiếp với `127.0.0.1:1`, không qua `cli()`.
  - Re-review `APPROVED`.
  - Kết quả cuối trên disposable: unit `OK (614 tests, 1516 assertions)`, destructive `OK (15 tests, 2304 assertions)`, sau suite còn 0 bảng.

### Task 4: Áp dụng lên DB đang dùng, regression, đóng P2

**Files:** Modify `HANDOFF.md`, `TASKS.md` (14.2), plan này (trạng thái).

- [x] **Step 1 (duyệt Docker):** teardown disposable: `docker compose -f compose.verify.yaml -p cbp2disposable20261124 down -v`. Trước đó kiểm tên project.
- **Trước Step 2 và Step 4:** nếu một lượt `artisan migrate` trước đó bị gián đoạn giữa các `CREATE TABLE` của migration framework, có thể đã có bảng framework mà `migrations` chưa có dòng tương ứng. Trước khi chạy lại `migrate`, so tập bảng framework đang có với các dòng `migrations` batch 2. Lệch thì dừng, báo người dùng; không tự `DROP`. (Ghi chú của review Task 2.)
- [x] **Step 2 (duyệt DB, verify dùng chung):**
  1. Kiểm `@@server_uuid` = `ac980b57-…`.
  2. `cinema:baseline-mark` → `migrate`, ghi output.
  3. Kiểm `migrations` có 4 dòng, có đủ 7 bảng framework, và số dòng của 30 bảng cũ (29 bảng nghiệp vụ cùng `schema_migrations`) không đổi so với trước (đếm trước/sau).
- [x] **Step 3 (duyệt PHPUnit):** full suite trên verify dùng chung: unit, integration, feature (35 test, gồm `SchemaDumpAtomicTest`), destructive (không opt-in; kỳ vọng 15 test: Fresh 3 + Baseline 7 + Seeder 5, cả 15 đỏ ở guard), jsdom. Kỳ vọng integration `1694` test, `33615` assertion. Baseline P1 là 33614; `Wave4Test::testWave4TablesAreSubsetAndTotalIs29` thêm 1 assertion ở Task 2. Assertion so bằng junit nếu tổng lệch (nợ của P1). Dán output.
- [x] **Step 4 (duyệt DB, dev):**
  1. `mysqldump` dữ liệu `cinema_booking` ra `storage/backup/cinema_booking-<ngày>.sql`, ghi kích thước và SHA-256. Chạy `mysqldump` của MySQL 8.4 trong container `db` để tránh lỗi TLS của client MariaDB.
  2. `cinema:baseline-mark` → `migrate`. `bin/migrate.php status` trên dev cần `--allow-dev-db`; lệnh này chỉ đọc.
  3. Số dòng 30 bảng cũ trước = sau. Tạm dừng `worker`/`scheduler` trong lúc ghi để số đếm không lẫn với việc tiến trình nền ghi DB.
  4. Smoke `GET /` và `/health` trên dev = 200.
- [x] **Step 5:** `graphify update .`; cập nhật HANDOFF (snapshot, uuid, hash dump, output) và TASKS 14.2 ✅ (chờ review).
- [x] **Step 6 (duyệt Git):** commit `docs: record P2 schema baseline` (`f085463`). Sau đó Codex review `04c27e7..HEAD` (read-only).
- **Bản đã làm (25/11/2026):**
  - **Step 1.** Gỡ disposable `cbp2disposable20261124` bằng `down -v` (2 container, volume, network). Stack verify dùng chung và stack dev không bị chạm.
  - **Step 2.** Verify dùng chung, UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`: có 30 bảng, chưa có bảng framework. Mark và migrate xong lên 37 bảng, `migrations` 4 dòng. Số dòng 30 bảng cũ không đổi.
  - **Step 3.**
    - Unit `OK (614 tests, 1516 assertions)`, feature `OK (35 tests, 119 assertions)`, integration `OK (1694 tests, 33615 assertions)`.
    - So junit với P1: chỉ lệch `Wave4Test` 26 → 27.
    - Destructive không opt-in: 15/15 đỏ ở guard `CINEMA_DESTRUCTIVE_DB_OK`. Sau đó DB không đổi.
    - jsdom 9/9 file đạt.
  - **Step 4.** Dev, UUID `fc1f6002-c95b-11f1-bd6c-62b023ee63cc`:
    - Backup `storage/backup/cinema_booking-20261125.sql`, 138980 byte, SHA-256 `4b4f445a39ef3fc3b510838268b44e3c61491d35926aec32581e9fad2b50775a`.
    - Mark và migrate xong lên 37 bảng, `migrations` 4 dòng. Số dòng 30 bảng cũ không đổi, status `9 applied`.
    - `/` và `/health` đều 200. `worker`/`scheduler` dừng trong lúc ghi rồi chạy lại, healthy.
  - **Step 5.** `graphify update .` chạy được: 5566 node, 17975 cạnh.

### Batch sửa sau review toàn branch

Review `04c27e7..f085463` kết luận `CHANGES_REQUESTED`: Spec có 2 blocker, 3 major, 2 minor; Standards có 1 minor, 1 nit. Người dùng đã duyệt bảng phân loại. Codex là writer, Opus chạy RED/GREEN. Commit `6d6570d`.

| # | Finding | Xử lý |
|---|---|---|
| B1 blocker | Thư mục `.laravel/` khiến Laravel đọc `providers.php` ở chỗ khác, bỏ qua `AppServiceProvider` cùng mọi guard | `bootstrap/app.php` nạp tường minh `withProviders(require providers.php, withBootstrapProviders: false)` |
| B2 blocker | Artisan con trong suite destructive có thể đọc config cache trỏ sang DB khác | `LaravelOverrideProbe` (config cache, `.laravel/`); guard destructive từ chối trước PDO; `verify_run.sh` dùng chung |
| M3 major | Hai `migrate` đồng thời trên DB rỗng cùng nạp dump | Hoãn, ghi ở "Rủi ro đã ghi nhận" |
| M4 major | `bin/migrate.php down` sau khi mark làm lệch hai lịch sử | `down` exit 15 khi có marker, kiểm trước SQL client |
| M5 major | `--schema-path` trỏ tới file có `USE` | Bác, ghi ở "Rủi ro đã ghi nhận" |
| m6 minor | `migrate --graceful` trả exit 0 khi guard từ chối | `handle()` ném lại `MigrationRefusedException` |
| m7 minor | Plan lỗi thời | Sửa Review Focus, File Structure, Task 1 Step 5, số bảng ở Task 4 |
| S minor | Thiếu ghi nhận stub Laravel | `THIRD-PARTY-NOTICES.md` |
| S nit | `shortcut:` hai dòng | Gộp về một dòng |

- **RED** trên disposable mới `cbp2disposable20261125`, UUID `393ba225-e843-11f1-a1e3-92a1e9e2ce25`:
  - unit có 7 lỗi;
  - feature có 1 failure (B1);
  - destructive có 2 failure trên 17 ca (M4, m6).
- **GREEN:**
  - Disposable:
    - unit `OK (621 tests, 1532 assertions)`;
    - feature `MigrationWiringTest` `OK (3 tests, 11 assertions)`;
    - destructive `OK (17 tests, 2388 assertions)`.
  - Verify dùng chung:
    - unit 621/1532;
    - feature `OK (36 tests, 120 assertions)`;
    - integration `OK (1694 tests, 33615 assertions)`, junit khớp 1694/1694 với Task 4.
- **Sự cố G2:**
  - Lượt integration đầu bị ngắt khi phiên kết thúc, để lại 54 dòng fixture `holdtest-…-05b4563aef` ở 17 bảng.
  - Lượt chạy lại đỏ 204 ca: 202 ca là guard "ngoài fixture" của test, 2 ca là timeout `FrontControllerBootTest` do tải; chạy riêng class này thì xanh.
  - Người dùng duyệt C1–C3. Opus xóa đúng 54 dòng theo id trong một transaction, `foreign_key_checks=0` chỉ trong session, kiểm orphan theo constraint nhiều cột (41 khóa, 0 orphan).
  - Integration sau đó xanh.
  - Bài học: kiểm orphan phải so cả bộ cột của constraint. Lần kiểm theo từng cột báo nhầm 308 dòng, và transaction đã rollback.
- **Baseline mới:** unit 621, feature 36, destructive 17. Integration giữ 1694/33615.

### Batch sửa 2 sau re-review toàn branch

Re-review `f085463..adf2167` kết luận `CHANGES_REQUESTED`. Phiên reviewer mới, đối chiếu biên bản vòng 1.

| Mục | Re-review | Xử lý |
|---|---|---|
| B1 | `resolved` | — |
| M3, M5 | `accepted` | Giữ ở mục rủi ro |
| M4, m6, S-minor, S-nit | `resolved` | — |
| **B2** blocker | `partially` | Laravel nạp dotenv **trước** khi tính đường dẫn cache, nên một file dotenv có thể đặt `APP_CONFIG_CACHE` trỏ sang stack khác. `LaravelOverrideProbe::paths()` nay nhận thêm `envFile` và `appEnv`, báo cả file dotenv, các biến thể `.*` và `.<APP_ENV>`. Thêm `forApplication()`; guard destructive và `verify_run.sh` dùng chung, bỏ bản trùng trong script |
| m7 | `partially` | Sửa Review Focus 1: guard đọc metadata và lịch sử migration, không chỉ `SHOW FULL TABLES`; dẫn tên ca `--graceful` |
| minor mới | — | `make:provider` ghi vào `.laravel/providers.php` khi có thư mục đó. Chỉ ghi `shortcut:` trong `bootstrap/app.php` và ghi rủi ro |
| nit mới | — | Thêm `shortcut:` trên `GuardedMigrateCommand::handle()` |

- Commit `8984fa1`, Codex là writer.
- RED trên disposable `cbp2disposable20261125`: unit probe `Tests: 7, Errors: 1, Failures: 3`. Ba ca cũ xanh vì PHP bỏ qua đối số dư.
- Disposable bị dừng (`Exited (255)`, `OOMKilled=false`, có lẽ Docker hoặc máy khởi động lại). Người dùng duyệt `start` lại. Volume còn nên UUID không đổi, vẫn 0 bảng.
- GREEN:
  - Disposable: unit `OK (625 tests, 1549 assertions)`, destructive `OK (17 tests, 2388 assertions)`, trước và sau suite đều 0 bảng.
  - Verify dùng chung: preflight `forApplication()` output rỗng; unit 625/1549; feature `OK (36 tests, 120 assertions)`; số dòng không đổi.
  - Không chạy integration, vì batch chỉ đổi probe, guard destructive, `verify_run.sh` và comment.
- **Baseline mới:** unit 625, feature 36, destructive 17. Integration là 1694/33615, lấy từ batch 1; batch 2 không chạy integration.

### Re-review lần 2 và đóng P2

- Re-review `adf2167..583dd7c` (phiên mới, đối chiếu biên bản lần 1) kết luận **`APPROVED`**.
  - **`resolved`:** B2, m7, nit; các mục `resolved` của lần 1 giữ nguyên.
  - **`accepted`:** minor `make:provider`, M3, M5.
- Còn 5 finding LOW:
  - 3 finding về docs đã sửa trong commit đóng P2: điều kiện của `make:provider` (comment trong `bootstrap/app.php` và mục rủi ro), File Structure thiếu dotenv, nguồn của số integration.
  - 2 finding về test ghi thành nợ ở "Rủi ro đã ghi nhận". Ghi chú về DNS/server ghi thành rủi ro.
- Disposable `cbp2disposable20261125` đã gỡ bằng `down -v` sau khi người dùng duyệt.

## Rủi ro đã ghi nhận

- `database/schema/mysql-schema.sql` sinh bằng `mysqldump` của MariaDB 11.8 và có dòng `/*M!999999\- enable the sandbox mode */` (dòng 1 và 865). Client nạp hiện cũng là MariaDB nên chạy được. Nếu đổi image sang client Oracle MySQL thì phải kiểm lại việc nạp dump, hoặc sinh lại dump bằng client mới.
- `db:seed` dùng thông điệp lỗi kết nối của Laravel, khác `bin/seed.php`. Chuẩn hóa khi bỏ seed legacy ở P11.
- **M3 và TOCTOU của M4:** chưa có khóa chung giữa các lệnh ghi schema.
  - Hai `artisan migrate` đồng thời trên DB chỉ có repository rỗng có thể cùng qua guard rồi cùng nạp dump. Dump có `DROP TABLE`, nên dữ liệu chèn trong khoảng giữa hai lần nạp sẽ mất.
  - Tương tự, `cinema:baseline-mark` chạy cùng lúc với `bin/migrate.php down` có thể chèn marker sau khi `down` đã kiểm.
  - Chỉ xảy ra khi khởi tạo DB mới hoặc khi có thao tác tay song song. Hai DB đang dùng đều đã mark.
  - Nâng cấp bằng `GET_LOCK` theo DB đích khi CI hoặc deploy tự động chạy `migrate`.
- **M5:** `migrate --schema-path=<file>` nạp mọi file người chạy chỉ định, kể cả file có `USE` sang schema khác. Việc này tương đương tự chạy `mysql < file`. Đường mặc định chỉ dùng `database/schema/mysql-schema.sql`, mà dump này không có `USE`.
- **B2 chưa kiểm runtime:** chưa có lượt chạy PHPUnit thật với `APP_CONFIG_CACHE`, `.laravel/` hoặc file dotenv để xác nhận guard từ chối trước PDO. Vị trí gọi được kiểm qua source. Logic phát hiện có unit test trên thư mục tạm, và một ca xác nhận workspace sạch trả `[]`.
  - Probe không xét `artisan --env=<x>`, vì harness không truyền cờ này.
  - Probe kiểm theo trạng thái lúc gọi. Nếu có tiến trình khác tạo file override trong lúc verify chạy thì probe không bắt được.
- **`make:provider` khi có `.laravel/`:** generator vẫn tạo class provider. Phần đăng ký thì phụ thuộc file `.laravel/providers.php` (`ServiceProvider::addProviderToBootstrapFile`): nếu file có, provider được ghi vào đó; nếu chỉ có thư mục, bước đăng ký bị bỏ qua. Trong cả hai trường hợp, app chỉ đọc `bootstrap/providers.php`, nên provider mới không được nạp. Repo không dùng `.laravel/`, và đường verify cùng test destructive từ chối chạy khi thư mục này tồn tại. Xem lại khi repo bắt đầu hỗ trợ `.laravel/`; trước đó, đăng ký tay vào `bootstrap/providers.php`.
- **Danh tính DB chỉ kiểm một lần:** PDO của tiến trình cha, Artisan con và trình nạp dump mở kết nối riêng, ở các thời điểm khác nhau. Nếu server hoặc DNS của `db` đổi sau khi UUID đã được kiểm, các kết nối sau có thể tới đích khác. Kết luận B2 dựa trên cấu hình Compose và workspace ổn định trong lượt chạy.
- **Nợ test** (làm cùng batch `fix/` cho nợ dao động assertion của P1):
  - `LaravelOverrideProbeTest` chưa có ca dương đi qua `forApplication()` với `APP_ENV` lấy từ process env và một app dựng trên thư mục tạm. Ca `'sub/x'` hiện chỉ gọi thẳng `paths()`.
  - `tearDown` chưa kiểm thư mục tạm đã thật sự biến mất. `Filesystem::deleteDirectory()` có thể trả `true` dù có lệnh xóa bên trong thất bại.
- **Integration bị ngắt để lại fixture:** test dọn dữ liệu ở `tearDown`, nên khi process bị dừng giữa chừng thì phần dọn không chạy. Lượt kế tiếp sẽ đỏ ở guard "ngoài fixture". Phải dọn theo id rồi mới chạy lại.

## Không làm trong P2

- Không chuyển `FreshDatabaseTest`/`Wave*Test` sang artisan. Không xóa `bin/migrate.php`, `bin/seed.php`, `seed_runner.php` (P11).
- Không dùng bảng `sessions`, `cache` hay `jobs` (P4, P8, P10). Không seed user hay mật khẩu.
