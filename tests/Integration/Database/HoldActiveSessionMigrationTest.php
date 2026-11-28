<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Tests\Support\TestDatabase as Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Migration 007: một hold `active` cho mỗi (suất, session) — cột generated
 * `seat_holds.active_session_id` + UQ `(showtime_id, active_session_id)`.
 *
 * Cô lập giống Wave3Test: chỉ chạy trên cinema_booking_test, mọi DML trong một
 * transaction và ROLLBACK ở tearDown; dùng suất fixture `w2show-open-1` và
 * `w2show-open-2-past-midnight`.
 * Hold có `session_id` NULL (fixture cũ của Wave3Test) cho `active_session_id`
 * NULL nên không bị UQ chặn — hành vi đó được giữ nguyên.
 */
final class HoldActiveSessionMigrationTest extends TestCase
{
    private PDO $pdo;
    private int $showtimeId;
    private int $otherShowtimeId;

    protected function setUp(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = 'cinema_booking_test';
        $this->pdo = (new Database($config))->pdo();
        $this->assertSame('cinema_booking_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());

        $this->showtimeId = $this->fixtureShowtimeId('w2show-open-1');
        $this->otherShowtimeId = $this->fixtureShowtimeId('w2show-open-2-past-midnight');
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testActiveSessionColumnIsGeneratedFromStatus(): void
    {
        $column = $this->pdo->query(
            "SELECT DATA_TYPE, COLUMN_TYPE, EXTRA, GENERATION_EXPRESSION
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'seat_holds' AND COLUMN_NAME = 'active_session_id'"
        )->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($column, 'Thiếu cột seat_holds.active_session_id.');
        $this->assertSame('bigint unsigned', $column['COLUMN_TYPE']);
        $this->assertSame('STORED GENERATED', $column['EXTRA']);
        $this->assertStringContainsString('active', (string) $column['GENERATION_EXPRESSION']);
        $this->assertStringContainsString('session_id', (string) $column['GENERATION_EXPRESSION']);

        $index = $this->pdo->query(
            "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols, MIN(NON_UNIQUE) AS non_unique
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'seat_holds'
               AND INDEX_NAME = 'uq_seat_holds_showtime_active_session'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('showtime_id,active_session_id', $index['cols']);
        $this->assertSame('0', (string) $index['non_unique']);
    }

    public function testGeneratedValueFollowsStatus(): void
    {
        $sessionId = $this->insertSession();
        $holdId = $this->insertHold('w7test-gen', $sessionId, $this->showtimeId, 'active');
        $this->assertSame((string) $sessionId, $this->activeSessionOf($holdId));

        $this->pdo->exec("UPDATE seat_holds SET status = 'released' WHERE id = {$holdId}");
        $this->assertNull($this->activeSessionOf($holdId));
    }

    public function testSecondActiveHoldSameSessionShowtimeIsRejected(): void
    {
        $sessionId = $this->insertSession();
        $this->insertHold('w7test-dup-1', $sessionId, $this->showtimeId, 'active');

        try {
            $this->insertHold('w7test-dup-2', $sessionId, $this->showtimeId, 'active');
            $this->fail('UQ phải chặn hold active thứ hai của cùng session + suất.');
        } catch (PDOException $e) {
            $this->assertSame('23000', $e->getCode());
            $this->assertStringContainsString('uq_seat_holds_showtime_active_session', $e->getMessage());
        }
    }

    public function testReleasedHoldDoesNotBlockNewActiveHold(): void
    {
        $sessionId = $this->insertSession();
        $this->insertHold('w7test-rel-1', $sessionId, $this->showtimeId, 'released');
        $this->insertHold('w7test-rel-2', $sessionId, $this->showtimeId, 'expired');

        $holdId = $this->insertHold('w7test-rel-3', $sessionId, $this->showtimeId, 'active');

        $this->assertSame((string) $sessionId, $this->activeSessionOf($holdId));
    }

    public function testSameSessionDifferentShowtimeAllowed(): void
    {
        $sessionId = $this->insertSession();
        $this->insertHold('w7test-st-1', $sessionId, $this->showtimeId, 'active');
        $holdId = $this->insertHold('w7test-st-2', $sessionId, $this->otherShowtimeId, 'active');

        $this->assertGreaterThan(0, $holdId);
    }

    public function testDifferentSessionsSameShowtimeAllowed(): void
    {
        $this->insertHold('w7test-ds-1', $this->insertSession(), $this->showtimeId, 'active');
        $holdId = $this->insertHold('w7test-ds-2', $this->insertSession(), $this->showtimeId, 'active');

        $this->assertGreaterThan(0, $holdId);
    }

    private function fixtureShowtimeId(string $title): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM showtimes WHERE movie_title_snapshot = ? LIMIT 1');
        $statement->execute([$title]);
        $id = (int) $statement->fetchColumn();
        $this->assertGreaterThan(0, $id, "Cần suất fixture {$title} từ seed đợt 2.");
        return $id;
    }

    private function insertSession(): int
    {
        $this->pdo->prepare(
            'INSERT INTO user_sessions (sid_hash, expires_at, created_at, updated_at)
             VALUES (?, UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([random_bytes(32)]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertHold(string $code, int $sessionId, int $showtimeId, string $status): int
    {
        $this->pdo->prepare(
            'INSERT INTO seat_holds (public_code, session_id, showtime_id, status, expires_at, hard_expires_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 5 MINUTE, UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE)'
        )->execute([$code, $sessionId, $showtimeId, $status]);
        return (int) $this->pdo->lastInsertId();
    }

    private function activeSessionOf(int $holdId): ?string
    {
        $value = $this->pdo->query("SELECT active_session_id FROM seat_holds WHERE id = {$holdId}")->fetchColumn();
        return $value === null ? null : (string) $value;
    }
}
