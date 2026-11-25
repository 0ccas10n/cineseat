<?php

declare(strict_types=1);

namespace CinemaBooking\Migrate;

/**
 * bin/lib/migrate_safety.php — guard truy cập DB + lập kế hoạch `up`,
 * TÁCH KHỎI script để unit test được mà không cần MySQL.
 *
 * Vì sao tách file: bin/migrate.php chạy tuần tự ở top-level rồi `exit()`,
 * không `require` được như thư viện. Đặt phần kiểm tra (hàm thuần, không
 * side-effect) vào đây thì test được bằng chuỗi/argv, KHÔNG mở kết nối nào.
 *
 * Nguyên tắc:
 * - Mặc định `cinema_booking` vẫn BỊ CHẶN y như trước; chỉ mở qua cờ tường
 *   minh `--allow-dev-db` + `CINEMA_APP_ENV=development` (phải được khai báo
 *   TƯỜNG MINH, không fallback) + tên DB trên config khớp `SELECT DATABASE()`
 *   của chính connection đó.
 * - DB hệ thống của MySQL KHÔNG BAO GIỜ mở, kể cả có cờ.
 * - `down` trên dev DB luôn bị chặn (MySQL DDL implicit commit — rollback
 *   dev DB không phải việc của công cụ này).
 * - Guard chạy TRƯỚC mọi DDL, kể cả `CREATE TABLE IF NOT EXISTS
 *   schema_migrations`; vì vậy các trường hợp bị từ chối không kết nối DB.
 * - `status` là lệnh CHỈ ĐỌC: không tạo bảng metadata, không DDL/DML.
 * - Lệnh `up` VÀ `down` có PREFLIGHT: toàn bộ version sẽ apply/rollback trong
 *   lượt đó được kiểm tra trước; executor SQL phải SẴN SÀNG thì mới được chạy,
 *   nếu không DỪNG TRƯỚC khi tạo bảng metadata hay apply/rollback version đầu
 *   tiên. `down` chỉ preflight khi CÓ version cần rollback (no-op thì không).
 * - `up` có thêm PREFLIGHT file `.up.sql`: mọi file trong lượt phải tồn tại và
 *   đọc được (exit 14), nếu không client nhận SQL rỗng, thoát 0 và metadata bị
 *   ghi cho một version chưa hề chạy DDL nào.
 */

/** DB cấm chạy DDL: dev DB + các DB hệ thống của MySQL. */
const FORBIDDEN_DATABASES = [
    'cinema_booking',
    'mysql',
    'information_schema',
    'performance_schema',
    'sys',
];

/** DB dev duy nhất được phép mở, và chỉ qua cờ tường minh. */
const DEV_DATABASE = 'cinema_booking';

/** Môi trường duy nhất được phép mở đường dev — phải khai báo tường minh. */
const DEV_ALLOWED_ENV = 'development';

/** Lệnh được phép trên dev DB. `down` không nằm trong danh sách này. */
const DEV_ALLOWED_COMMANDS = ['up', 'status'];

/** Tên marker trong repository Laravel, kiểm đồng bộ với LegacyBaseline::MARKER qua unit test. */
const LEGACY_BASELINE_MARKER = '2026_11_24_000000_legacy_baseline_001_009';

/** Trạng thái bảng metadata `schema_migrations`. */
const METADATA_PRESENT = 'present';
const METADATA_MISSING = 'missing';

final class MigrateRefused extends \RuntimeException
{
    public function __construct(string $message, private readonly int $exitCode)
    {
        parent::__construct($message);
    }

    public function exitCode(): int
    {
        return $this->exitCode;
    }
}

/**
 * Env app ĐỌC THẲNG, không fallback.
 *
 * `getenv()` trả false khi biến chưa được khai báo. Fallback sang
 * 'development' ở đây sẽ biến "chưa khai báo" thành "được phép vượt guard",
 * nên đường dev phải thấy giá trị khai báo TƯỜNG MINH.
 */
function rawAppEnv(): string
{
    $value = getenv('CINEMA_APP_ENV');
    return $value === false ? '' : $value;
}

/**
 * Chặn trước khi mở connection: tên DB có được phép chạy DDL không.
 *
 * Trả về tên DB khi được phép. Ném MigrateRefused khi bị từ chối.
 * Với DB không nằm trong danh sách cấm (vd `cinema_booking_test`) hàm trả về
 * nguyên trạng — đường test hiện tại không đổi, kể cả khi env không phải
 * 'development'.
 *
 * @param string $appEnv giá trị CINEMA_APP_ENV đọc thẳng (rawAppEnv()).
 * @throws MigrateRefused
 */
function assertDatabaseAllowed(
    ?string $configName,
    string $appEnv,
    string $command,
    bool $allowDevDb
): string {
    if ($configName === null || $configName === '') {
        throw new MigrateRefused('CINEMA_DB_NAME is empty.', 2);
    }

    if (!in_array($configName, FORBIDDEN_DATABASES, true)) {
        return $configName;
    }

    $refuseMessage = "Refusing to migrate against forbidden database: {$configName}. "
        . "Use CINEMA_DB_NAME=cinema_booking_test (or another non-dev name). "
        . 'For the dev DB, pass --allow-dev-db explicitly.';

    // DB hệ thống: không có lối nào để mở.
    if ($configName !== DEV_DATABASE) {
        throw new MigrateRefused($refuseMessage, 3);
    }

    if (!$allowDevDb) {
        throw new MigrateRefused($refuseMessage, 3);
    }

    if ($appEnv !== DEV_ALLOWED_ENV) {
        throw new MigrateRefused(
            "Refusing --allow-dev-db for '{$configName}': CINEMA_APP_ENV must be "
            . "declared explicitly as '" . DEV_ALLOWED_ENV . "', got '{$appEnv}'.",
            3
        );
    }

    if (!in_array($command, DEV_ALLOWED_COMMANDS, true)) {
        throw new MigrateRefused(
            "Refusing to run '{$command}' on development database '{$configName}'. "
            . 'Allowed on dev DB: ' . implode(', ', DEV_ALLOWED_COMMANDS) . '.',
            3
        );
    }

    return $configName;
}

/**
 * Sau khi đã kết nối: DB trên connection thật phải khớp tên DB trong config.
 *
 * Chỉ gọi cho đường dev. `CINEMA_DB_NAME` là biến môi trường nên có thể nói
 * dối; chỉ `SELECT DATABASE()` trên chính connection mới đáng tin.
 *
 * @throws MigrateRefused
 */
function assertConnectedToTarget(string $configName, ?string $actualDbName): void
{
    if ($actualDbName !== $configName) {
        $actual = $actualDbName ?? '(unknown)';
        throw new MigrateRefused(
            "Refusing --allow-dev-db: connection is on database '{$actual}', "
            . "config says '{$configName}'.",
            3
        );
    }
}

/** @param callable(string): bool $markerExists */
function assertLegacyDownAllowed(bool $repositoryExists, callable $markerExists): void
{
    if ($repositoryExists && $markerExists(LEGACY_BASELINE_MARKER)) {
        throw new MigrateRefused(
            "Refusing 'down': Laravel legacy baseline is marked; roll back through a coordinated procedure.",
            15
        );
    }
}

/**
 * File SQL có chứa directive `DELIMITER` không?
 *
 * `DELIMITER` là chỉ dẫn phía client `mysql`; server KHÔNG hiểu. Cố ý không
 * viết parser SQL — chỉ nhận diện một dòng lệnh bắt đầu bằng `DELIMITER`
 * (ngoài comment `--`).
 */
function containsDelimiterDirective(string $sql): bool
{
    return preg_match('/^[ \t]*DELIMITER\b/mi', $sql) === 1;
}

/**
 * Executor SQL có sẵn sàng nhận file chứa `DELIMITER` không?
 *
 * Từ phiên 25, `up` chạy MỌI file `.up.sql` qua client `mysql` (xem
 * bin/lib/sql_client.php), client hiểu `DELIMITER` ⇒ không còn chặn 005 chỉ vì
 * directive đó. Điều kiện còn lại là executable có thật và chạy được.
 */
function assertClientReady(?string $clientPath, bool $clientUsable, string $command = 'up'): void
{
    if ($clientUsable) {
        return;
    }

    throw new MigrateRefused(
        "Refusing '{$command}': the SQL client is not available at "
        . ($clientPath ?? '(unknown)') . '. bin/migrate.php now runs every migration '
        . 'file through that client (it is the only executor that understands the '
        . 'DELIMITER directive used by migration 005), and metadata is recorded '
        . 'only after the client exits successfully. Install it in the app image '
        . '(see docker/php/Dockerfile) or pass --sql-client=<path> to an existing '
        . 'binary. No metadata table was created and no migration was applied.',
        12
    );
}

/**
 * Mọi file `.up.sql` sẽ chạy trong lượt `up` này có tồn tại và đọc được không?
 *
 * Kiểm tra này chạy CÙNG CẤP `assertClientReady`, tức trước mọi DDL (kể cả
 * `CREATE TABLE schema_migrations`). Nếu thiếu: callback apply sẽ gửi SQL RỖNG
 * cho client, client thoát 0 và metadata bị ghi cho một version chưa hề chạy
 * DDL nào — âm thầm đánh dấu "đã apply" sai.
 *
 * @param array<int,array{version:string, up:?string, down:?string}> $migrations
 * @param array<string,array<string,string>> $applied
 * @throws MigrateRefused
 */
function assertUpFilesReadable(array $migrations, array $applied, ?string $versionArg): void
{
    $byVersion = [];
    foreach ($migrations as $m) {
        $byVersion[$m['version']] = $m['up'];
    }

    foreach (selectPendingMigrations($migrations, $applied, $versionArg) as $version) {
        $path = $byVersion[$version] ?? null;
        if ($path === null) {
            throw new MigrateRefused(
                "Refusing 'up': migration {$version} has no .up.sql file. "
                . 'No metadata table was created and no migration was applied.',
                14
            );
        }
        if (!is_readable($path)) {
            throw new MigrateRefused(
                "Refusing 'up': cannot read {$path}. "
                . 'No metadata table was created and no migration was applied.',
                14
            );
        }
    }
}

/**
 * Trạng thái bảng metadata `schema_migrations`.
 *
 * `$existsQuery` trả true nếu bảng tồn tại. KHÔNG nuốt exception: lỗi
 * connection / quyền truy cập phải nổi lên, tuyệt đối không quy thành
 * METADATA_MISSING (sẽ báo nhầm "DB chưa migrate").
 *
 * @param callable():bool $existsQuery
 * @throws MigrateRefused|\Throwable
 */
function detectMetadataState(callable $existsQuery): string
{
    return $existsQuery() ? METADATA_PRESENT : METADATA_MISSING;
}

/**
 * Đọc danh sách version đã apply.
 *
 * Khi bảng metadata không tồn tại → không có version nào đã apply, và KHÔNG
 * đọc gì thêm (không query, không ghi). Khi bảng tồn tại → gọi `$readRows`;
 * lỗi đọc nổi lên, không bị coi là "chưa migrate".
 *
 * @param callable():array<string,array<string,string>> $readRows
 * @return array<string,array<string,string>>
 */
function resolveAppliedVersions(string $metadataState, callable $readRows): array
{
    if ($metadataState === METADATA_MISSING) {
        return [];
    }

    return $readRows();
}

/**
 * Lệnh nào được phép TẠO bảng metadata `schema_migrations`?
 *
 * - `status`: KHÔNG — lệnh chỉ đọc.
 * - `down`:   KHÔNG — không có metadata thì không có gì để rollback; tạo bảng
 *             chỉ để xoá dòng rỗng là thao tác ghi không cần thiết.
 * - `up`:     CÓ — nhưng chỉ SAU khi preflight đã đạt (xem executeUp).
 */
function shouldEnsureMetadataTable(string $command): bool
{
    return $command === 'up';
}

/**
 * Danh sách version sẽ được apply trong lượt `up` này (đã bỏ qua version
 * đã apply và version ngoài `--to`).
 *
 * @param array<int,array{version:string, up:?string, down:?string}> $migrations
 * @param array<string,array<string,string>> $applied
 * @return list<string>
 */
function selectPendingMigrations(
    array $migrations,
    array $applied,
    ?string $versionArg
): array {
    $out = [];
    foreach ($migrations as $m) {
        $version = $m['version'];
        if (isset($applied[$version])) {
            continue;
        }
        if ($versionArg !== null && strcmp($version, $versionArg) > 0) {
            continue;
        }
        $out[] = $version;
    }

    return $out;
}

/**
 * Lập kế hoạch rồi thực thi lượt `up`, theo thứ tự an toàn:
 *
 *   1) PREFLIGHT — executor SQL phải SẴN SÀNG (client hiểu `DELIMITER`, hiện
 *      diện và chạy được) VÀ mọi file `.up.sql` của lượt này phải tồn tại, đọc
 *      được. Không đạt thì DỪNG NGAY, TRƯỚC khi tạo bảng metadata và TRƯỚC khi
 *      apply version đầu tiên.
 *   2) Tạo bảng metadata (callback) — chỉ sau khi preflight đã đạt.
 *   3) Apply lần lượt (callback); callback ném lỗi thì dừng ngay, không apply
 *      version sau, không ghi metadata cho version đang lỗi.
 *
 * @param array<int,array{version:string, up:?string, down:?string}> $migrations
 * @param array<string,array<string,string>> $applied
 * @param callable():void $assertExecutorReady preflight executor (ném MigrateRefused)
 * @param callable():void $ensureMetadata
 * @param callable(string):void $applyVersion
 * @return list<string> các version đã apply
 * @throws MigrateRefused
 */
function executeUp(
    array $migrations,
    array $applied,
    ?string $versionArg,
    callable $assertExecutorReady,
    callable $ensureMetadata,
    callable $applyVersion
): array {
    $toApply = selectPendingMigrations($migrations, $applied, $versionArg);

    $assertExecutorReady();
    assertUpFilesReadable($migrations, $applied, $versionArg);

    $ensureMetadata();

    $done = [];
    foreach ($toApply as $version) {
        $applyVersion($version);
        $done[] = $version;
    }

    return $done;
}