<?php
/**
 * PHỤC HỒI MỘT LẦN — schema `auth_rate_limits` trên `cinema_booking_test`.
 *
 * Bối cảnh: bảng bị mất AUTO_INCREMENT + toàn bộ index do test cũ dùng
 * `CREATE TABLE ... AS SELECT` (không copy index) rồi restore sai.
 * Migration 005 ĐÃ ĐÚNG và đã `applied` → KHÔNG sửa 005, KHÔNG sửa
 * `schema_migrations`, KHÔNG tạo migration nghiệp vụ 006 chỉ để tái tạo
 * schema vốn đã được định nghĩa đúng.
 *
 * Script này CHỈ bổ sung các cấu trúc đã đối chiếu là thiếu/sai, lấy
 * `database/migrations/2026_10_20_005_auth_rate_limits.up.sql` làm chuẩn.
 * KHÔNG DROP/RENAME/recreate bảng. KHÔNG DELETE/UPDATE dữ liệu.
 *
 * HARD GUARD: chỉ chạy trên `cinema_booking_test`. Dừng trước DDL nếu dữ liệu
 * không thỏa PK/UQ.
 *
 * LƯU Ý: MySQL DDL KHÔNG có transaction rollback. Script kiểm tra lại điều
 * kiện trước TỪNG bước và báo trạng thái dở dang nếu giữa chừng lỗi.
 *
 * Chạy: docker exec cinema_booking_app php /var/www/html/scripts/repair_auth_rate_limits_schema.php
 * Bằng chứng phải lưu trước: docker exec cinema_booking_app php /var/www/html/scripts/audit_auth_rate_limits_schema.php
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

const TARGET_DB = 'cinema_booking_test';
const TABLE = 'auth_rate_limits';

function abort(string $msg): never
{
    fwrite(STDERR, "STOP: {$msg}\n");
    fwrite(STDERR, "Trạng thái có thể đã dở dang — chạy lại audit để kiểm tra trước khi tiếp.\n");
    exit(1);
}

$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        getenv('CINEMA_DB_HOST') ?: 'db',
        getenv('CINEMA_DB_PORT') ?: '3306',
        TARGET_DB
    ),
    getenv('CINEMA_DB_USER') ?: 'cinema_app',
    getenv('CINEMA_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

// ---- HARD GUARD ----
$actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== TARGET_DB) {
    fwrite(STDERR, "STOP: refusing to run on non-test DB: {$actualDb}\n");
    exit(1);
}
echo "[guard] DB = {$actualDb} OK\n";

$steps = 0;
function done(string $msg): void
{
    global $steps;
    $steps++;
    echo "  [{$steps}] {$msg}\n";
}

function indexes(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SHOW INDEX FROM `' . TABLE . '`')->fetchAll() as $r) {
        $r = array_change_key_case($r, CASE_LOWER);
        $out[$r['key_name']][(int) $r['seq_in_index']] = $r['column_name'];
    }
    foreach ($out as &$cols) {
        ksort($cols);
        $cols = array_values($cols);
    }
    return $out;
}

function extraOf(PDO $pdo, string $col): string
{
    $stmt = $pdo->prepare(
        'SELECT extra FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $stmt->execute([TABLE, $col]);
    return strtolower((string) $stmt->fetchColumn());
}

// ---- ĐỐI CHIẾU TRƯỚC KHI DDL ----
echo "\n[pre-check] Đối chiếu với migration 005\n";

$typeStmt = $pdo->prepare(
    'SELECT column_type, is_nullable FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
);
$typeStmt->execute([TABLE, 'id']);
$idCol = $typeStmt->fetch();
if ($idCol === false) {
    abort('Bảng `' . TABLE . '` không tồn tại — không phải trường hợp này script xử lý.');
}
$idCol = array_change_key_case($idCol, CASE_LOWER);
if ($idCol['column_type'] !== 'bigint unsigned') {
    abort('Kiểu cột `id` là `' . $idCol['column_type'] . '`, không phải `bigint unsigned`. Dừng.');
}
echo "  cột `id`: {$idCol['column_type']} nullable={$idCol['is_nullable']} (đúng chuẩn)\n";

// Kiểm tra dữ liệu thỏa PK / UQ trước khi thêm constraint.
$total = (int) $pdo->query('SELECT COUNT(*) FROM `' . TABLE . '`')->fetchColumn();
echo "  rows hiện tại: {$total}\n";

if ($total > 0) {
    $nullId = (int) $pdo->query('SELECT COUNT(*) FROM `' . TABLE . '` WHERE id IS NULL')->fetchColumn();
    if ($nullId > 0) {
        abort("{$nullId} row có id NULL — không thể thêm PRIMARY KEY. Cần quyết định cách gán id.");
    }
    $dupeId = (int) $pdo->query(
        'SELECT COALESCE(SUM(c - 1), 0) FROM (SELECT COUNT(*) c FROM `' . TABLE . '` GROUP BY id HAVING c > 1) t'
    )->fetchColumn();
    if ($dupeId > 0) {
        abort("{$dupeId} row trùng `id` — không thể thêm PRIMARY KEY. DỪNG, không tự deduplicate.");
    }
    $dupeUq = (int) $pdo->query(
        'SELECT COALESCE(SUM(c - 1), 0) FROM (
            SELECT COUNT(*) c FROM `' . TABLE . '`
            GROUP BY action, scope, scope_key, window_start HAVING c > 1
         ) t'
    )->fetchColumn();
    if ($dupeUq > 0) {
        abort("{$dupeUq} row trùng (action, scope, scope_key, window_start) — không thể thêm UNIQUE KEY. DỪNG.");
    }
    $nullUq = (int) $pdo->query(
        'SELECT COUNT(*) FROM `' . TABLE . '`
         WHERE action IS NULL OR scope IS NULL OR scope_key IS NULL OR window_start IS NULL'
    )->fetchColumn();
    if ($nullUq > 0) {
        abort("{$nullUq} row có NULL trong cột của UNIQUE KEY. DỪNG.");
    }
    echo "  dữ liệu thỏa PK + UNIQUE KEY — có thể thêm constraint an toàn\n";
} else {
    echo "  bảng rỗng — thêm constraint không có rủi ro dữ liệu\n";
}

// ---- BACKUP TRƯỚC KHI SỬA ----
echo "\n[backup] Lưu cấu trúc + dữ liệu trước khi sửa\n";
$backupDir = '/var/www/html/storage/backup';
if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
    abort('Không tạo được thư mục backup: ' . $backupDir);
}
$stamp = date('Ymd_His');
$schemaFile = $backupDir . '/' . TABLE . '_structure_' . $stamp . '.txt';
$dataFile = $backupDir . '/' . TABLE . '_data_' . $stamp . '.sql';

$createSql = $pdo->query('SHOW CREATE TABLE `' . TABLE . '`')->fetch();
file_put_contents($schemaFile, $createSql['Create Table'] ?? $createSql['CREATE TABLE'] ?? '');
echo "  cấu trúc: {$schemaFile}\n";

// mysqldump chỉ 1 bảng, không option nhạy cảm; dùng --no-data=false
$dumpCmd = sprintf(
    'mysqldump -h%s -u%s -p%s --no-create-info --complete-insert --skip-lock-tables '
    . '%s %s > %s 2>/dev/null',
    escapeshellarg(getenv('CINEMA_DB_HOST') ?: 'db'),
    escapeshellarg(getenv('CINEMA_DB_USER') ?: 'cinema_app'),
    escapeshellarg(getenv('CINEMA_DB_PASSWORD') ?: ''),
    escapeshellarg(TARGET_DB),
    escapeshellarg(TABLE),
    escapeshellarg($dataFile)
);
exec($dumpCmd, $out, $rc);
if ($rc !== 0) {
    @unlink($dataFile);
    // Không có mysqldump → vẫn an toàn nếu bảng rỗng.
    if ($total > 0) {
        abort("mysqldump thất bại (rc={$rc}) mà bảng có dữ liệu — DỪNG trước DDL.");
    }
    echo "  mysqldump không khả dụng (rc={$rc}); bảng rỗng nên bản sao dữ liệu không cần\n";
} else {
    echo "  dữ liệu:   {$dataFile}\n";
}

// ---- DDL: chỉ thêm cấu trúc thiếu, kiểm tra lại trước mỗi bước ----
echo "\n[repair] Thêm cấu trúc thiếu (không DROP/RENAME/recreate)\n";

$idx = indexes($pdo);
// Thứ tự bắt buộc của MySQL: PRIMARY KEY trước, rồi mới gắn AUTO_INCREMENT
// (1075: "there can be only one auto column and it must be defined as a key").
if (!isset($idx['PRIMARY'])) {
    $pdo->exec('ALTER TABLE `' . TABLE . '` ADD PRIMARY KEY (id)');
    done('ADD PRIMARY KEY (id)');
} else {
    echo "  (bỏ qua) PRIMARY đã có\n";
}

$idx = indexes($pdo);
if (!str_contains(extraOf($pdo, 'id'), 'auto_increment')) {
    $pdo->exec('ALTER TABLE `' . TABLE . '` MODIFY COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
    done('MODIFY id → BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
} else {
    echo "  (bỏ qua) `id` đã AUTO_INCREMENT\n";
}

$idx = indexes($pdo);
if (!isset($idx['uq_auth_rate_limits_window'])) {
    $dup = (int) $pdo->query(
        'SELECT COALESCE(SUM(c - 1), 0) FROM (
            SELECT COUNT(*) c FROM `' . TABLE . '`
            GROUP BY action, scope, scope_key, window_start HAVING c > 1
         ) t'
    )->fetchColumn();
    if ($dup > 0) {
        abort("Re-check: {$dup} row trùng UQ ngay trước khi thêm key. DỪNG.");
    }
    $pdo->exec(
        'ALTER TABLE `' . TABLE . '` '
        . 'ADD UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start)'
    );
    done('ADD UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start)');
} else {
    echo "  (bỏ qua) uq_auth_rate_limits_window đã có\n";
}

$idx = indexes($pdo);
if (!isset($idx['idx_auth_rate_limits_window_start'])) {
    $pdo->exec('ALTER TABLE `' . TABLE . '` ADD KEY idx_auth_rate_limits_window_start (window_start)');
    done('ADD KEY idx_auth_rate_limits_window_start (window_start)');
} else {
    echo "  (bỏ qua) idx_auth_rate_limits_window_start đã có\n";
}

// ---- VERIFY ----
echo "\n[verify] Cấu trúc sau phục hồi\n";
$finalIdx = indexes($pdo);
$expect = [
    'PRIMARY'                           => ['id'],
    'uq_auth_rate_limits_window'        => ['action', 'scope', 'scope_key', 'window_start'],
    'idx_auth_rate_limits_window_start' => ['window_start'],
];
$ok = true;
foreach ($expect as $name => $cols) {
    if (!isset($finalIdx[$name])) {
        echo "  MISSING {$name}\n";
        $ok = false;
        continue;
    }
    if ($finalIdx[$name] !== $cols) {
        printf("  DIFF %s expected=[%s] actual=[%s]\n", $name, implode(',', $cols), implode(',', $finalIdx[$name]));
        $ok = false;
        continue;
    }
    printf("  OK %-34s [%s]\n", $name, implode(',', $finalIdx[$name]));
}
$extra = array_diff(array_keys($finalIdx), array_keys($expect));
if ($extra !== []) {
    echo "  UNEXPECTED extra index: " . implode(', ', $extra) . "\n";
    $ok = false;
}
if (!str_contains(extraOf($pdo, 'id'), 'auto_increment')) {
    echo "  DIFF id chưa AUTO_INCREMENT\n";
    $ok = false;
} else {
    echo "  OK id AUTO_INCREMENT\n";
}

$rowsAfter = (int) $pdo->query('SELECT COUNT(*) FROM `' . TABLE . '`')->fetchColumn();
if ($rowsAfter !== $total) {
    echo "  DIFF rows trước={$total} sau={$rowsAfter} — dữ liệu bị đổi, KHÔNG đúng như bảo toàn\n";
    $ok = false;
} else {
    echo "  OK rows bảo toàn: {$rowsAfter}\n";
}

echo "\n" . ($ok ? "REPAIR COMPLETE — schema khớp migration 005\n" : "REPAIR INCOMPLETE — xem các dòng DIFF/MISSING ở trên\n");
exit($ok ? 0 : 1);