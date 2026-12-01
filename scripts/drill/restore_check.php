<?php

// Ảnh chụp chỉ đọc của database để so trước và sau khôi phục (O01): số dòng và CHECKSUM TABLE mọi bảng,
// dòng mồ côi theo mọi khóa ngoại, bất biến ghế/đơn/vé. Chạy khi `app`, `worker`, `scheduler` đang dừng.
// Mã thoát 1 khi có dòng mồ côi hoặc vi phạm bất biến.

declare(strict_types=1);

require __DIR__ . '/guard.php';

$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_NAME')),
    (string) getenv('CINEMA_DB_USER'),
    (string) getenv('CINEMA_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$scalar = static fn (string $sql): string => (string) $pdo->query($sql)->fetchColumn();
$failures = 0;

$tables = $pdo->query(
    "SELECT table_name FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name"
)->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $checksum = (string) $pdo->query("CHECKSUM TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC)['Checksum'];
    echo "table {$table} rows=", $scalar("SELECT COUNT(*) FROM `{$table}`"), " checksum={$checksum}\n";
}

$keys = [];
$columns = $pdo->query(
    'SELECT constraint_name, table_name, column_name, referenced_table_name, referenced_column_name
     FROM information_schema.key_column_usage
     WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL
     ORDER BY table_name, constraint_name, ordinal_position'
)->fetchAll(PDO::FETCH_NUM);
foreach ($columns as [$constraint, $table, $column, $parent, $parentColumn]) {
    $key = &$keys["{$table}.{$constraint}"];
    $key['table'] = $table;
    $key['parent'] = $parent;
    $key['present'][] = "child.`{$column}` IS NOT NULL";
    $key['match'][] = "parent.`{$parentColumn}` = child.`{$column}`";
    unset($key);
}
foreach ($keys as $name => $key) {
    $orphans = $scalar(
        "SELECT COUNT(*) FROM `{$key['table']}` child WHERE " . implode(' AND ', $key['present'])
        . " AND NOT EXISTS (SELECT 1 FROM `{$key['parent']}` parent WHERE " . implode(' AND ', $key['match']) . ')'
    );
    $failures += (int) $orphans;
    echo "fk {$name} orphans={$orphans}\n";
}

$invariants = [
    'held_seat_without_active_hold' => "SELECT COUNT(*) FROM showtime_seats s
        LEFT JOIN seat_holds h ON h.id = s.hold_id AND h.showtime_id = s.showtime_id AND h.status = 'active'
        WHERE s.status = 'held' AND h.id IS NULL",
    'pending_seat_without_pending_booking' => "SELECT COUNT(*) FROM showtime_seats s
        LEFT JOIN bookings b ON b.id = s.booking_id AND b.showtime_id = s.showtime_id AND b.status = 'pending_payment'
        WHERE s.status = 'pending_payment' AND b.id IS NULL",
    'sold_seat_without_confirmed_booking' => "SELECT COUNT(*) FROM showtime_seats s
        LEFT JOIN bookings b ON b.id = s.booking_id AND b.showtime_id = s.showtime_id AND b.status = 'confirmed'
        WHERE s.status = 'sold' AND b.id IS NULL",
    // Đối chiếu từng bộ (đơn, suất, ghế): tổng số khớp vẫn có thể che hai ghế bị đổi chủ cho nhau.
    'sold_or_pending_seat_not_in_its_booking_items' => "SELECT COUNT(*) FROM showtime_seats s
        LEFT JOIN booking_items i
            ON i.booking_id = s.booking_id AND i.showtime_id = s.showtime_id AND i.seat_id = s.seat_id
        WHERE s.status IN ('sold', 'pending_payment') AND i.id IS NULL",
    'live_booking_item_without_its_seat' => "SELECT COUNT(*) FROM booking_items i
        JOIN bookings b ON b.id = i.booking_id AND b.status IN ('pending_payment', 'confirmed')
        LEFT JOIN showtime_seats s
            ON s.booking_id = i.booking_id AND s.showtime_id = i.showtime_id AND s.seat_id = i.seat_id
            AND s.status = IF(b.status = 'confirmed', 'sold', 'pending_payment')
        WHERE s.seat_id IS NULL",
    'confirmed_booking_item_without_ticket' => "SELECT COUNT(*) FROM booking_items i
        JOIN bookings b ON b.id = i.booking_id AND b.status = 'confirmed'
        LEFT JOIN tickets t ON t.booking_item_id = i.id
        WHERE t.id IS NULL",
    'ticket_not_matching_its_booking_item' => "SELECT COUNT(*) FROM tickets t
        JOIN booking_items i ON i.id = t.booking_item_id
        WHERE t.booking_id <> i.booking_id OR t.showtime_id <> i.showtime_id OR t.seat_id <> i.seat_id",
    'ticket_without_confirmed_booking' => "SELECT COUNT(*) FROM tickets t
        JOIN bookings b ON b.id = t.booking_id WHERE b.status <> 'confirmed'",
    'seat_in_two_live_bookings' => "SELECT COUNT(*) FROM (
        SELECT i.showtime_id, i.seat_id FROM booking_items i
        JOIN bookings b ON b.id = i.booking_id AND b.status IN ('pending_payment', 'confirmed')
        GROUP BY i.showtime_id, i.seat_id HAVING COUNT(*) > 1) duplicated",
];
foreach ($invariants as $name => $sql) {
    $violations = $scalar($sql);
    $failures += (int) $violations;
    echo "invariant {$name} violations={$violations}\n";
}

exit($failures === 0 ? 0 : 1);
