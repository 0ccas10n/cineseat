<?php

// Đo O04 trên stack diễn tập: p50/p95/max, request/giây, số theo mã trạng thái, chờ khóa dòng và deadlock.
// Chạy ở container riêng để không chạy chung tiến trình với Apache:
//
//   docker compose … run --rm --no-deps app php scripts/drill/load_test.php <read|hold_distinct|hold_contended|hold_spread|book_pay>
//   php scripts/drill/load_test.php --self-check
//
// Các kịch bản giữ ghế cần suất còn trống hoàn toàn (tạo bằng `seed.php showtimes <n>`). Mỗi kịch bản xóa bảng
// `cache` của DB diễn tập trước khi đo để bộ đếm rate limit bắt đầu từ 0, và giữ số request dưới hạn mức theo IP.

declare(strict_types=1);

/** Phân vị theo thứ hạng gần nhất: giá trị tại vị trí ceil(p/100 × n) của dãy đã sắp. */
function percentile(array $values, int $percent): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);

    return (float) $values[(int) ceil($percent * count($values) / 100) - 1];
}

/** Mọi request của pha trả đúng phân bố mã trạng thái mong đợi (không thiếu, không thừa mã nào). */
function hasStatuses(array $result, array $expected): bool
{
    ksort($expected);

    return $result['statuses'] === $expected;
}

if (($argv[1] ?? '') === '--self-check') {
    $checks = [
        percentile(range(1, 100), 95) === 95.0,
        percentile(range(100, 1), 50) === 50.0,
        percentile([7], 95) === 7.0,
        percentile([1, 2, 3, 4], 95) === 4.0,
        percentile([], 95) === 0.0,
        hasStatuses(['statuses' => [201 => 1, 409 => 99]], [409 => 99, 201 => 1]),
        !hasStatuses(['statuses' => [201 => 1, 500 => 99]], [201 => 1, 409 => 99]),
        !hasStatuses(['statuses' => [500 => 80]], [201 => 80]),
    ];
    echo count(array_filter($checks)), '/', count($checks), " checks passed\n";
    exit(in_array(false, $checks, true) ? 1 : 0);
}

require __DIR__ . '/guard.php';
require __DIR__ . '/client.php';

const BASE_URL = 'http://app';

$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_NAME')),
    (string) getenv('CINEMA_DB_USER'),
    (string) getenv('CINEMA_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

/**
 * Chạy `$total` request, tối đa `$concurrency` cùng lúc. `$prepare($i, $slot)` trả handle đã cấu hình; một slot
 * chỉ có một request đang chạy nên khách gắn theo slot dùng lại được.
 *
 * @return array<string,mixed>
 */
function measure(int $total, int $concurrency, callable $prepare): array
{
    $multi = curl_multi_init();
    $free = range(0, $concurrency - 1);
    $active = [];
    $times = [];
    $statuses = [];
    $next = 0;
    $started = hrtime(true);
    while ($next < $total || $active !== []) {
        while ($next < $total && $free !== []) {
            $slot = array_shift($free);
            $handle = $prepare($next++, $slot);
            curl_multi_add_handle($multi, $handle);
            $active[spl_object_id($handle)] = $slot;
        }
        curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 0.05);
        }
        while ($done = curl_multi_info_read($multi)) {
            $handle = $done['handle'];
            $status = $done['result'] === CURLE_OK
                ? (string) curl_getinfo($handle, CURLINFO_RESPONSE_CODE)
                : ($done['result'] === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'curl_' . $done['result']);
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            $times[] = curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000;
            curl_multi_remove_handle($multi, $handle);
            $free[] = $active[spl_object_id($handle)];
            unset($active[spl_object_id($handle)]);
        }
    }
    $elapsed = (hrtime(true) - $started) / 1e9;
    curl_multi_close($multi);
    ksort($statuses);

    return [
        'requests' => $total,
        'concurrency' => $concurrency,
        'p50_ms' => round(percentile($times, 50), 1),
        'p95_ms' => round(percentile($times, 95), 1),
        'max_ms' => round(max($times), 1),
        'rps' => round($total / $elapsed, 1),
        'statuses' => $statuses,
    ];
}

/** @return array<string,int> */
function lockCounters(PDO $pdo): array
{
    $counters = [];
    foreach ($pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock%'")->fetchAll(PDO::FETCH_NUM) as [$name, $value]) {
        $counters[$name] = (int) $value;
    }
    // Cần quyền PROCESS cho user diễn tập (docs/runbooks/backup-restore.md, mục "Đo tải").
    $counters['deadlocks'] = (int) $pdo->query(
        "SELECT count FROM information_schema.innodb_metrics WHERE name = 'lock_deadlocks'"
    )->fetchColumn();

    return $counters;
}

/** Đo một pha và in một dòng JSON kèm chênh lệch bộ đếm khóa. */
function report(PDO $pdo, string $name, int $total, int $concurrency, callable $prepare): array
{
    $before = lockCounters($pdo);
    $result = measure($total, $concurrency, $prepare);
    $after = lockCounters($pdo);
    $result = ['scenario' => $name] + $result + [
        'row_lock_waits' => $after['Innodb_row_lock_waits'] - $before['Innodb_row_lock_waits'],
        'row_lock_time_ms' => $after['Innodb_row_lock_time'] - $before['Innodb_row_lock_time'],
        'deadlocks' => $after['deadlocks'] - $before['deadlocks'],
    ];
    echo json_encode($result), PHP_EOL;

    return $result;
}

/** @return list<int> Suất đang mở bán và chưa ghế nào bị giữ hay bán, mới nhất trước. */
function emptyShowtimes(PDO $pdo, int $count): array
{
    $ids = $pdo->query(
        "SELECT s.id FROM showtimes s JOIN showtime_seats seat ON seat.showtime_id = s.id
         WHERE s.status = 'open' AND s.starts_at > UTC_TIMESTAMP()
         GROUP BY s.id HAVING SUM(seat.status <> 'available') = 0 ORDER BY s.id DESC LIMIT {$count}"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) < $count) {
        throw new RuntimeException("Cần {$count} suất trống; tạo thêm bằng seed.php showtimes.");
    }

    return array_map('intval', $ids);
}

/** @return list<int> */
function seatIds(PDO $pdo, int $showtimeId): array
{
    return array_map('intval', $pdo->query(
        "SELECT seat_id FROM showtime_seats WHERE showtime_id = {$showtimeId} ORDER BY seat_id"
    )->fetchAll(PDO::FETCH_COLUMN));
}

/** @return list<DrillClient> Khách đã mở phiên (không tính vào số đo); khách i dùng suất `$showtimeOf($i)`. */
function openClients(int $count, callable $showtimeOf): array
{
    $clients = [];
    for ($i = 0; $i < $count; $i++) {
        $clients[$i] = new DrillClient(BASE_URL);
        $clients[$i]->start($showtimeOf($i));
    }

    return $clients;
}

$scenario = $argv[1] ?? '';
$pdo->exec('DELETE FROM cache');

if ($scenario === 'read') {
    $showtimeId = (int) $pdo->query("SELECT MAX(id) FROM showtimes WHERE status = 'open'")->fetchColumn();
    $pages = [
        'home' => '/',
        'movie' => '/movies?slug=fixture-loc-phuong-2026',
        'seat_map' => "/api/showtime-seats?showtime_id={$showtimeId}",
    ];
    $allOk = true;
    foreach ($pages as $name => $path) {
        foreach ([1, 10, 50] as $concurrency) {
            // Mỗi slot là một khách giữ cookie, như người duyệt lại trang.
            $clients = [];
            for ($slot = 0; $slot < $concurrency; $slot++) {
                $clients[$slot] = new DrillClient(BASE_URL);
                $clients[$slot]->expect(200, $path);
            }
            $result = report($pdo, "read_{$name}", 500, $concurrency, static fn (int $i, int $slot) => $clients[$slot]->prepare($path));
            $allOk = $allOk && hasStatuses($result, [200 => 500]);
        }
    }
    exit($allOk ? 0 : 1);
} elseif ($scenario === 'hold_distinct' || $scenario === 'hold_contended' || $scenario === 'hold_spread') {
    $showtimes = emptyShowtimes($pdo, $scenario === 'hold_spread' ? 10 : 1);
    // Phòng R1 có 80 ghế: mỗi khách một ghế riêng thì tối đa 80 khách.
    $count = $scenario === 'hold_contended' ? 100 : 80;
    $showtimeOf = static fn (int $i): int => $showtimes[$i % count($showtimes)];
    $seats = array_map(static fn (int $id): array => seatIds($pdo, $id), $showtimes);
    $clients = openClients($count, $showtimeOf);
    $result = report($pdo, $scenario, $count, 50, static function (int $i) use ($scenario, $clients, $showtimes, $showtimeOf, $seats) {
        $index = $i % count($showtimes);
        $chosen = $scenario === 'hold_contended'
            ? [$seats[0][0], $seats[0][1]]
            : [$seats[$index][intdiv($i, count($showtimes))]];

        return $clients[$i]->prepare('/api/holds', ['showtime_id' => $showtimeOf($i), 'seat_ids' => $chosen]);
    });
    [$held, $holds] = array_map('intval', $pdo->query(
        "SELECT COUNT(*), COUNT(DISTINCT hold_id) FROM showtime_seats
         WHERE status = 'held' AND showtime_id IN (" . implode(',', $showtimes) . ')'
    )->fetch(PDO::FETCH_NUM));
    // Tranh ghế: đúng một khách thắng cả hai ghế. Còn lại: mỗi khách thành công giữ đúng một ghế của mình.
    $consistent = $scenario === 'hold_contended'
        ? hasStatuses($result, [201 => 1, 409 => $count - 1]) && $held === 2 && $holds === 1
        : hasStatuses($result, [201 => $count]) && $held === $count && $holds === $count;
    echo json_encode(['scenario' => $scenario, 'held_seats' => $held, 'holds' => $holds, 'consistent' => $consistent]), PHP_EOL;
    exit($consistent ? 0 : 1);
} elseif ($scenario === 'book_pay') {
    $showtime = emptyShowtimes($pdo, 1)[0];
    $seats = seatIds($pdo, $showtime);
    $clients = openClients(50, static fn (): int => $showtime);
    $holds = [];
    foreach ($clients as $i => $client) {
        $holds[$i] = (string) $client->expect(201, '/api/holds', ['showtime_id' => $showtime, 'seat_ids' => [$seats[$i]]])['json']['hold']['code'];
    }
    $handles = [];
    $created = report($pdo, 'booking_create', 50, 25, static function (int $i) use ($clients, $holds, &$handles) {
        return $handles[$i] = $clients[$i]->prepare('/api/bookings', [
            'hold_code' => $holds[$i],
            'contact' => ['name' => 'Khách đo tải', 'email' => 'drill@example.com'],
        ]);
    });
    $codes = [];
    foreach ($handles as $i => $handle) {
        $json = json_decode((string) curl_multi_getcontent($handle), true);
        $codes[$i] = (string) ($json['booking']['code'] ?? '');
    }
    $started = report($pdo, 'payment_start', 50, 25, static function (int $i) use ($clients, $codes) {
        return $clients[$i]->prepare(
            '/api/bookings/pay',
            ['booking_code' => $codes[$i], 'provider' => 'fake'],
            ['Idempotency-Key: ' . bin2hex(random_bytes(16))]
        );
    });
    // Mỗi đơn: ghế chờ trả tiền đúng ghế khách đó đã giữ, và đúng một lượt thanh toán đang chờ.
    $owned = $pdo->prepare(
        "SELECT (SELECT COUNT(*) FROM showtime_seats s WHERE s.booking_id = b.id AND s.seat_id = ? AND s.status = 'pending_payment'),
                (SELECT COUNT(*) FROM payment_transactions p WHERE p.booking_id = b.id AND p.status = 'pending')
         FROM bookings b WHERE b.public_code = ?"
    );
    $matched = 0;
    foreach ($codes as $i => $code) {
        $owned->execute([$seats[$i], $code]);
        $matched += (int) ($owned->fetch(PDO::FETCH_NUM) === [1, 1]);
    }
    $consistent = hasStatuses($created, [201 => 50]) && hasStatuses($started, [201 => 50]) && $matched === 50;
    echo json_encode(['scenario' => $scenario, 'bookings_with_seat_and_attempt' => $matched, 'consistent' => $consistent]), PHP_EOL;
    exit($consistent ? 0 : 1);
} else {
    fwrite(STDERR, "Kịch bản: read | hold_distinct | hold_contended | hold_spread | book_pay\n");
    exit(2);
}
