<?php
/**
 * ĐỌC-ONLY audit schema `auth_rate_limits` trên cinema_booking_test.
 * Không in scope_key/dữ liệu nhạy cảm — chỉ đếm và so khớp.
 *
 * Chạy: docker exec cinema_booking_app php /var/www/html/scripts/audit_auth_rate_limits_schema.php
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$dbName = 'cinema_booking_test';
$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        getenv('CINEMA_DB_HOST') ?: 'db',
        getenv('CINEMA_DB_PORT') ?: '3306',
        $dbName
    ),
    getenv('CINEMA_DB_USER') ?: 'cinema_app',
    getenv('CINEMA_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== $dbName) {
    fwrite(STDERR, "ABORT: refusing to audit non-test DB: {$actualDb}\n");
    exit(1);
}
echo "DB guard OK: {$actualDb}\n\n";

// ---- Chuẩn lấy từ migration 005 ----
$expectedColumns = [
    'id'            => ['type' => 'bigint unsigned', 'nullable' => 'NO', 'extra' => 'auto_increment'],
    'action'        => ['type' => 'varchar(16)',   'nullable' => 'NO', 'extra' => ''],
    'scope'         => ['type' => 'varchar(16)',   'nullable' => 'NO', 'extra' => ''],
    'scope_key'     => ['type' => 'varchar(128)',  'nullable' => 'NO', 'extra' => ''],
    'window_start'  => ['type' => 'datetime(6)',   'nullable' => 'NO', 'extra' => ''],
    'count'         => ['type' => 'int unsigned',  'nullable' => 'NO', 'extra' => ''],
    'created_at'    => ['type' => 'datetime(6)',   'nullable' => 'YES', 'extra' => ''],
    'updated_at'    => ['type' => 'datetime(6)',   'nullable' => 'YES', 'extra' => ''],
];
$expectedIndexes = [
    'PRIMARY'                           => 1,
    'uq_auth_rate_limits_window'        => 4,
    'idx_auth_rate_limits_window_start' => 1,
];
$expectedU = ['PRIMARY' => ['id'], 'uq_auth_rate_limits_window' => ['action', 'scope', 'scope_key', 'window_start']];

echo "=== 1. COLUMNS ===\n";
$rows = $pdo->query(
    'SELECT column_name, column_type, is_nullable, extra, column_default, ordinal_position
     FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = "auth_rate_limits"
     ORDER BY ordinal_position'
)->fetchAll();

$actual = [];
foreach ($rows as $r) {
    $r = array_change_key_case($r, CASE_LOWER);
    $actual[$r['column_name']] = [
        'type' => strtolower($r['column_type']),
        'nullable' => $r['is_nullable'],
        'extra' => strtolower($r['extra']),
        'default' => $r['column_default'],
    ];
}
printf("  %-14s %-22s %-16s %-10s %s\n", 'COLUMN', 'EXPECTED', 'ACTUAL', 'STATUS', 'DETAIL');
foreach ($expectedColumns as $col => $exp) {
    if (!isset($actual[$col])) {
        printf("  %-14s %-22s %-16s %-10s %s\n", $col, $exp['type'], '(missing)', 'MISSING', '');
        continue;
    }
    $act = $actual[$col];
    $problems = [];
    if ($act['type'] !== $exp['type']) {
        $problems[] = "type {$act['type']} != {$exp['type']}";
    }
    if ($act['nullable'] !== $exp['nullable']) {
        $problems[] = "nullable {$act['nullable']} != {$exp['nullable']}";
    }
    if ($act['extra'] !== $exp['extra']) {
        $problems[] = "extra '{$act['extra']}' != '{$exp['extra']}'";
    }
    printf(
        "  %-14s %-22s %-16s %-10s %s\n",
        $col,
        $exp['type'] . ($exp['extra'] !== '' ? " / {$exp['extra']}" : ''),
        $act['type'] . ($act['extra'] !== '' ? " / {$act['extra']}" : ''),
        $problems === [] ? 'OK' : 'DIFF',
        implode('; ', $problems)
    );
}
$extraCols = array_diff(array_keys($actual), array_keys($expectedColumns));
if ($extraCols !== []) {
    echo "  EXTRA columns not in migration 005: " . implode(', ', $extraCols) . "\n";
}

echo "\n=== 2. INDEXES (SHOW INDEX) ===\n";
$idxRows = $pdo->query('SHOW INDEX FROM auth_rate_limits')->fetchAll();
$actualIdx = [];
foreach ($idxRows as $r) {
    $r = array_change_key_case($r, CASE_LOWER);
    $actualIdx[$r['key_name']]['seq'] = (int) $r['seq_in_index'];
    $actualIdx[$r['key_name']]['non_unique'] = (int) $r['non_unique'];
    $actualIdx[$r['key_name']]['cols'][(int) $r['seq_in_index']] = $r['column_name'];
}
if ($actualIdx === []) {
    echo "  (no index at all)\n";
}
ksort($actualIdx);
foreach ($actualIdx as $name => $info) {
    ksort($info['cols']);
    $cols = implode(',', $info['cols']);
    $kind = $info['non_unique'] === 0 ? 'UNIQUE' : 'INDEX ';
    $expCols = $expectedIndexes[$name] ?? null;
    printf(
        "  %-8s %-34s cols=%-2d %-45s %s\n",
        $kind,
        $name,
        count($info['cols']),
        $cols,
        $expCols === null ? 'UNEXPECTED' : (count($info['cols']) === $expCols ? 'OK' : 'DIFF')
    );
}
foreach ($expectedIndexes as $name => $n) {
    if (!isset($actualIdx[$name])) {
        printf("  %-8s %-34s cols=%-2d %-45s %s\n", 'MISSING', $name, 0, '-', 'MISSING');
    }
}

echo "\n=== 3. UNIQUE KEY COLUMN ORDER ===\n";
foreach ($expectedU as $name => $expCols) {
    if (!isset($actualIdx[$name])) {
        printf("  %-34s MISSING — sẽ không thể thêm UQ nếu chưa khôi phục\n", $name);
        continue;
    }
    $got = $actualIdx[$name]['cols'];
    ksort($got);
    $ok = array_values($got) === $expCols;
    printf("  %-34s %-6s expected=[%s] actual=[%s]\n", $name, $ok ? 'OK' : 'DIFF', implode(',', $expCols), implode(',', $got));
}

echo "\n=== 4. DATA INTEGRITY (read-only counts, KHÔNG in giá trị) ===\n";
$total = (int) $pdo->query('SELECT COUNT(*) FROM auth_rate_limits')->fetchColumn();
echo "  total rows:            {$total}\n";
$nullId = (int) $pdo->query('SELECT COUNT(*) FROM auth_rate_limits WHERE id IS NULL')->fetchColumn();
echo "  rows with id IS NULL:  {$nullId}\n";
$nullCols = (int) $pdo->query(
    'SELECT COUNT(*) FROM auth_rate_limits
     WHERE action IS NULL OR scope IS NULL OR scope_key IS NULL OR window_start IS NULL'
)->fetchColumn();
echo "  rows NULL in UQ cols:  {$nullCols}\n";
if ($total > 0) {
    $dupeId = (int) $pdo->query(
        'SELECT COALESCE(SUM(c - 1), 0) FROM (SELECT COUNT(*) c FROM auth_rate_limits GROUP BY id HAVING c > 1) t'
    )->fetchColumn();
    echo "  duplicate id groups (excess rows): {$dupeId}\n";
    $dupeUq = (int) $pdo->query(
        'SELECT COALESCE(SUM(c - 1), 0) FROM (
            SELECT COUNT(*) c FROM auth_rate_limits
            GROUP BY action, scope, scope_key, window_start HAVING c > 1
         ) t'
    )->fetchColumn();
    echo "  duplicate UQ groups (excess rows): {$dupeUq}\n";
} else {
    echo "  duplicate checks: skipped (table empty)\n";
}

echo "\n=== 5. RESIDUE TABLES (bảng backup/legacy do test để lại) ===\n";
$residue = $pdo->query(
    'SELECT table_name FROM information_schema.tables
     WHERE table_schema = DATABASE()
       AND (table_name LIKE "auth_rate_limits%" OR table_name LIKE "%_save%" OR table_name LIKE "%_legacy%")
     ORDER BY table_name'
)->fetchAll();
if ($residue === []) {
    echo "  (none)\n";
} else {
    foreach ($residue as $r) {
        $t = $r['table_name'] ?? $r['TABLE_NAME'];
        $n = (int) $pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
        printf("  %-32s rows=%d\n", $t, $n);
    }
}

echo "\n=== 6. RELATED MIGRATION STATE ===\n";
$m = $pdo->query(
    "SELECT version, applied_at, checksum FROM schema_migrations WHERE version LIKE '%005%'"
)->fetchAll();
foreach ($m as $r) {
    printf(
        "  %s applied_at=%s checksum=%s\n",
        $r['version'] ?? $r['VERSION'],
        $r['applied_at'] ?? $r['APPLIED_AT'],
        substr($r['checksum'] ?? $r['CHECKSUM'], 0, 12) . '...'
    );
}
if ($m === []) {
    echo "  migration 005: NOT RECORDED\n";
}
echo "\nAUDIT COMPLETE (read-only)\n";