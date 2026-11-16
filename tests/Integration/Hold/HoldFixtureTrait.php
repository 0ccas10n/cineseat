<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Tests\Integration\Auth\AuthFixtureTrait;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Fixture dùng chung cho test HoldService (đơn connection và race nhiều connection).
 *
 * Fixture (rạp, phòng 10 ghế, suất, inventory, session) được commit để worker ở
 * connection khác cũng thấy. Hold do service tạo thuộc suất của test nên dọn theo
 * showtime ID của test; mọi thứ khác dọn đúng ID đã ghi lại, rồi so toàn row với
 * baseline. Advisory lock `fixture-dml` giữ trên connection fixture tới cuối tearDown.
 */
trait HoldFixtureTrait
{
    use AuthFixtureTrait;

    private const PREFIX = 'holdtest-';
    private const SEATS_PER_ROOM = 10;

    /** Bảng so toàn row trước/sau test; khóa sắp xếp là PK. */
    private const BASELINE_TABLES = [
        'cinemas' => 'id',
        'rooms' => 'id',
        'seat_types' => 'id',
        'seats' => 'id',
        'movies' => 'id',
        'showtimes' => 'id',
        'showtime_seats' => 'showtime_id, seat_id',
        'bookings' => 'id',
        'booking_items' => 'id',
        'booking_concessions' => 'id',
        'payment_transactions' => 'id',
        'payment_notifications' => 'id',
        'payment_reviews' => 'id',
        'refunds' => 'id',
        'tickets' => 'id',
        'booking_access_tokens' => 'id',
        'outbox_messages' => 'id',
        'concessions' => 'id',
        'seat_holds' => 'id',
        'user_sessions' => 'id',
        'idempotency_keys' => 'id',
    ];

    private const LOCK_NAME = 'cinema_booking_test:fixture-dml';
    private const LOCK_TIMEOUT_SECONDS = 10;

    private PDO $pdo;
    /** @var array<string,list<int>> */
    private array $ids = [];
    /** @var array<string,list<array<string,mixed>>> */
    private array $baseline = [];
    private bool $lockHeld = false;
    /** Khác null ⇒ còn process/transaction chưa xác nhận kết thúc: không được DELETE fixture. */
    private ?string $cleanupBlocked = null;

    /** Guard môi trường verify + identity, rồi lấy lock và chụp baseline. */
    private function setUpHoldFixture(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        $this->pdo = $this->authPdo();
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** Gọi sau khi mọi đối tượng test đã tạo xong: lỗi setUp trước điểm này không giữ lock. */
    private function lockAndSnapshot(): void
    {
        $this->acquireExclusiveLock();
        $this->baseline = $this->databaseState();
    }

    private function tearDownHoldFixture(string $label): void
    {
        if (!$this->lockHeld) {
            return;
        }

        if ($this->cleanupBlocked !== null) {
            error_log("[{$label}] cleanup BLOCKED: {$this->cleanupBlocked}");
            $this->fail('BLOCKED: ' . $this->cleanupBlocked . ' (bỏ qua DELETE fixture; lock nhả khi connection đóng)');
        }

        $errors = [];
        try {
            if ($this->pdo->inTransaction() && $this->pdo->rollBack() !== true) {
                throw new RuntimeException('rollBack() trả về false.');
            }
            $this->deleteOwned();
            $this->assertSame($this->baseline, $this->databaseState(), 'Cleanup phải trả DB về đúng trạng thái trước test.');
            $this->releaseExclusiveLock();
        } catch (Throwable $e) {
            // Không nhả lock khi chưa xác nhận sạch: lock tự nhả khi connection đóng.
            $errors[] = get_class($e) . ': ' . $e->getMessage();
        }

        if ($errors !== []) {
            error_log("[{$label}] cleanup: " . implode(' | ', $errors));
            $this->fail('Cleanup chưa hoàn tất: ' . implode(' | ', $errors));
        }
    }

    /**
     * Rạp + phòng 1 hàng × 10 ghế + suất (mặc định open, đang bán, chiếu sau 3 ngày) + inventory available.
     *
     * @return array{showtimeId:int,roomId:int,seats:list<int>}
     */
    private function makeFixture(string $status = 'open', string $salesOpen = '-1 hour', string $salesClose = '+1 day'): array
    {
        $tag = bin2hex(random_bytes(5));
        $this->pdo->prepare('INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([self::PREFIX . 'c-' . $tag, 'Hold Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->track('cinemas');

        $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, ?, 1, 1)'
        )->execute([$cinemaId, self::PREFIX . 'r-' . $tag, 'Room ' . $tag, self::SEATS_PER_ROOM]);
        $roomId = $this->track('rooms');

        $this->pdo->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute([self::PREFIX . 'st-' . $tag, 'Ghế hold test']);
        $seatTypeId = $this->track('seat_types');

        $seats = [];
        for ($col = 1; $col <= self::SEATS_PER_ROOM; $col++) {
            $this->pdo->prepare(
                'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
                 VALUES (?, ?, ?, ?, 1, ?, 1)'
            )->execute([$roomId, $seatTypeId, 'A' . $col, 'A', $col]);
            $seats[] = $this->track('seats');
        }

        $this->pdo->prepare('INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, ?)')
            ->execute([self::PREFIX . 'm-' . $tag, 'Phim hold ' . $tag, 'published']);
        $movieId = $this->track('movies');

        $now = $this->dbNow();
        $startsAt = $now->modify('+3 days');
        $endsAt = $startsAt->modify('+120 minutes');
        $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, 1, ?, ?, ?, ?, ?)'
        )->execute([
            $movieId,
            $roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+15 minutes')),
            $this->at($now->modify($salesOpen)),
            $this->at($now->modify($salesClose)),
            self::PREFIX . 'show-' . $tag,
            '2D',
            'vi',
            $status,
            $this->at($now),
            $this->at($now),
        ]);
        $showtimeId = $this->track('showtimes');

        $insert = $this->pdo->prepare(
            "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                    seat_type_snapshot, price_vnd, status)
             VALUES (?, ?, ?, ?, ?, 'A', ?, 1, 'Ghế hold test', 75000, 'available')"
        );
        foreach ($seats as $index => $seatId) {
            $insert->execute([$showtimeId, $seatId, $roomId, $seatTypeId, 'A' . ($index + 1), $index + 1]);
        }

        return ['showtimeId' => $showtimeId, 'roomId' => $roomId, 'seats' => $seats];
    }

    /** Guest session còn hạn; owner của hold là `user_sessions.id`. */
    private function makeSession(): int
    {
        $this->pdo->prepare(
            'INSERT INTO user_sessions (sid_hash, expires_at, created_at, updated_at)
             VALUES (?, UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([random_bytes(32)]);
        $id = (int) $this->pdo->lastInsertId();
        $this->trackSessionId($id);
        return $id;
    }

    /** Session ứng với secret cookie do route phát ra; ghi nhận để cleanup. */
    private function trackSessionBySecret(string $secret): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM user_sessions WHERE sid_hash = ?');
        $statement->execute([hash('sha256', $secret, true)]);
        $id = (int) $statement->fetchColumn();
        $this->assertGreaterThan(0, $id, 'Không thấy session của cookie vừa phát.');
        $this->trackSessionId($id);
        return $id;
    }

    /** Lùi hạn hold và ghế của nó về quá khứ (giữ CHECK expires_at <= hard_expires_at). */
    private function forceExpired(string $publicCode): void
    {
        $hold = $this->holdByCode($publicCode);
        $past = $this->at($this->dbNow()->modify('-1 second'));
        $this->pdo->prepare('UPDATE seat_holds SET expires_at = ? WHERE id = ?')->execute([$past, $hold['id']]);
        $this->pdo->prepare("UPDATE showtime_seats SET expires_at = ? WHERE hold_id = ? AND status = 'held'")
            ->execute([$past, $hold['id']]);
    }

    /** Lùi lease idempotency về quá khứ để kiểm takeover (F1a). */
    private function forceLeaseExpired(int $idempotencyId): void
    {
        $this->pdo->prepare('UPDATE idempotency_keys SET lease_until = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE id = ?')
            ->execute([$idempotencyId]);
    }

    /**
     * Toàn row `seat_holds` + `showtime_seats` của suất, sắp theo PK — để chứng minh "không ghi".
     *
     * @return array{holds:list<array<string,mixed>>,seats:list<array<string,mixed>>}
     */
    private function inventorySnapshot(int $showtimeId): array
    {
        $holds = $this->pdo->prepare('SELECT * FROM seat_holds WHERE showtime_id = ? ORDER BY id');
        $holds->execute([$showtimeId]);
        $seats = $this->pdo->prepare('SELECT * FROM showtime_seats WHERE showtime_id = ? ORDER BY showtime_id, seat_id');
        $seats->execute([$showtimeId]);
        return ['holds' => $holds->fetchAll(), 'seats' => $seats->fetchAll()];
    }

    /** @return array<string,mixed> hàng `idempotency_keys` thô */
    private function idempotencyRow(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM idempotency_keys WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        $this->assertIsArray($row, "Không thấy idempotency_keys id {$id}.");
        return $row;
    }

    /** @return array<string,mixed> */
    private function holdByCode(string $publicCode): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM seat_holds WHERE public_code = ?');
        $statement->execute([$publicCode]);
        $row = $statement->fetch();
        $this->assertIsArray($row, "Không thấy hold {$publicCode}.");
        return $row;
    }

    /** @return array<string,mixed> */
    private function seat(int $showtimeId, int $seatId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM showtime_seats WHERE showtime_id = ? AND seat_id = ?');
        $statement->execute([$showtimeId, $seatId]);
        $row = $statement->fetch();
        $this->assertIsArray($row);
        return $row;
    }

    private function holdCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM seat_holds WHERE showtime_id = ?');
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    private function availableCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ? AND status = 'available'");
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    private function showtimeColumn(int $showtimeId, string $column): string
    {
        $statement = $this->pdo->prepare("SELECT {$column} FROM showtimes WHERE id = ?");
        $statement->execute([$showtimeId]);
        return (string) $statement->fetchColumn();
    }

    private function track(string $table): int
    {
        $id = (int) $this->pdo->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function dbNow(): DateTimeImmutable
    {
        return $this->utc((string) $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function databaseState(): array
    {
        $state = [];
        foreach (self::BASELINE_TABLES as $table => $orderBy) {
            $state[$table] = $this->pdo->query("SELECT * FROM {$table} ORDER BY {$orderBy}")->fetchAll();
        }
        return $state;
    }

    /**
     * Xóa con trước cha. Inventory và hold chỉ có thể thuộc suất do test tạo nên dọn theo showtime ID;
     * phần còn lại xóa đúng ID đã ghi, mỗi ID đúng một lần.
     */
    private function deleteOwned(): void
    {
        $showtimeIds = $this->ids['showtimes'] ?? [];
        // tickets CÓ showtime_id (khác booking_concessions/payment_transactions dưới) — xóa
        // trước booking_items vì FK composite fk_tickets_booking_item_composite RESTRICT (M2b).
        $this->deleteWhereIn('tickets', 'showtime_id', $showtimeIds, false);
        $this->deleteWhereIn('booking_items', 'showtime_id', $showtimeIds, false);
        if ($showtimeIds !== []) {
            // booking_concessions không có showtime_id; dọn qua booking_id của đúng các suất test sở hữu.
            $placeholders = implode(', ', array_fill(0, count($showtimeIds), '?'));
            $this->pdo->prepare(
                "DELETE FROM booking_concessions WHERE booking_id IN (
                    SELECT id FROM bookings WHERE showtime_id IN ({$placeholders})
                )"
            )->execute(array_values($showtimeIds));
            // FK refund → review → attempt: chỉ dọn các dòng thuộc suất fixture sở hữu.
            foreach (['refunds', 'payment_reviews'] as $table) {
                $this->pdo->prepare(
                    "DELETE FROM {$table} WHERE transaction_id IN (
                        SELECT id FROM payment_transactions WHERE booking_id IN (
                            SELECT id FROM bookings WHERE showtime_id IN ({$placeholders})
                        )
                    )"
                )->execute(array_values($showtimeIds));
            }
            // payment_notifications không có showtime_id; dọn qua transaction_id của đúng các
            // payment_transactions thuộc suất test. PHẢI xóa trước payment_transactions (FK
            // fk_payment_notifications_tx RESTRICT, M2b).
            $this->pdo->prepare(
                "DELETE FROM payment_notifications WHERE transaction_id IN (
                    SELECT id FROM payment_transactions WHERE booking_id IN (
                        SELECT id FROM bookings WHERE showtime_id IN ({$placeholders})
                    )
                )"
            )->execute(array_values($showtimeIds));
            // Booking đã confirmed (M2b) giữ FK ngược bookings.confirmed_payment_id → chính dòng
            // payment_transactions sắp xóa (fk_bookings_confirmed_payment RESTRICT) — PHẢI gỡ
            // tham chiếu đó TRƯỚC, đổi tạm status khỏi 'confirmed' trong CÙNG UPDATE để không vi
            // phạm CHECK ck_bookings_confirmed_payment_required; dòng này sắp bị xóa hẳn ngay sau.
            $this->pdo->prepare(
                "UPDATE bookings SET status = 'cancelled', confirmed_payment_id = NULL
                 WHERE showtime_id IN ({$placeholders}) AND confirmed_payment_id IS NOT NULL"
            )->execute(array_values($showtimeIds));
            // payment_transactions không có showtime_id; dọn qua booking_id như booking_concessions.
            // PHẢI xóa trước bookings (FK fk_payment_transactions_booking RESTRICT).
            $this->pdo->prepare(
                "DELETE FROM payment_transactions WHERE booking_id IN (
                    SELECT id FROM bookings WHERE showtime_id IN ({$placeholders})
                )"
            )->execute(array_values($showtimeIds));
            // booking_access_tokens không có showtime_id; dọn qua booking_id (M2b). FK CASCADE
            // tới bookings nên không BẮT BUỘC xóa trước, nhưng xóa tường minh cho rõ (D8).
            $this->pdo->prepare(
                "DELETE FROM booking_access_tokens WHERE booking_id IN (
                    SELECT id FROM bookings WHERE showtime_id IN ({$placeholders})
                )"
            )->execute(array_values($showtimeIds));
            // outbox_messages không có FK nghiệp vụ nào (không bị chặn nếu bỏ qua, nhưng sẽ tích
            // rác mồ côi qua các lần test) — dọn theo aggregate_type/aggregate_id (M2b).
            $this->pdo->prepare(
                "DELETE FROM outbox_messages WHERE aggregate_type = 'booking' AND aggregate_id IN (
                    SELECT id FROM bookings WHERE showtime_id IN ({$placeholders})
                )"
            )->execute(array_values($showtimeIds));
        }
        $this->deleteWhereIn('showtime_seats', 'showtime_id', $showtimeIds, false);
        $this->deleteWhereIn('bookings', 'showtime_id', $showtimeIds, false);
        $this->deleteWhereIn('seat_holds', 'showtime_id', $showtimeIds, false);
        foreach (['showtimes', 'seats', 'seat_types', 'rooms', 'movies', 'cinemas', 'concessions'] as $table) {
            $this->deleteWhereIn($table, 'id', $this->ids[$table] ?? [], true);
            unset($this->ids[$table]);
        }
        // Bucket rate limit theo scope session chỉ thuộc session do test sở hữu.
        if ($this->authSessionIds !== []) {
            $keys = array_map('strval', $this->authSessionIds);
            $this->pdo->prepare(
                "DELETE FROM auth_rate_limits WHERE scope = 'session' AND scope_key IN ("
                . implode(', ', array_fill(0, count($keys), '?')) . ')'
            )->execute($keys);
            // Key idempotency chỉ thuộc actor scope `session:<id>` của session do test sở hữu.
            $scopes = array_map(
                static fn (int $id): string => hash('sha256', 'session:' . $id, true),
                $this->authSessionIds
            );
            $this->pdo->prepare(
                'DELETE FROM idempotency_keys WHERE actor_scope_hash IN ('
                . implode(', ', array_fill(0, count($scopes), '?')) . ')'
            )->execute($scopes);
        }
        $this->cleanupTracked();
    }

    /** @param list<int> $ids */
    private function deleteWhereIn(string $table, string $column, array $ids, bool $exact): void
    {
        if ($ids === []) {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare("DELETE FROM {$table} WHERE {$column} IN ({$placeholders})");
        $statement->execute(array_values($ids));
        if ($exact && $statement->rowCount() !== count($ids)) {
            throw new RuntimeException("DELETE {$table} xóa {$statement->rowCount()} row, kỳ vọng " . count($ids) . '.');
        }
    }

    private function acquireExclusiveLock(): void
    {
        $statement = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute([self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS]);
        $acquired = $statement->fetchColumn();
        if ($acquired === null || (string) $acquired !== '1') {
            $this->fail('BLOCKED: không lấy được advisory lock ' . self::LOCK_NAME . '.');
        }
        $this->lockHeld = true;
    }

    private function releaseExclusiveLock(): void
    {
        $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([self::LOCK_NAME]);
        if ((string) $statement->fetchColumn() !== '1') {
            throw new RuntimeException('RELEASE_LOCK không trả 1.');
        }
        $this->lockHeld = false;
    }
}
