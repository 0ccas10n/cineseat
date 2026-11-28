<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Tests\Support\TestDatabase as Database;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Migration 008: cột fencing token `idempotency_keys.lease_token` (F1a, TASKS 13.1).
 *
 * Cô lập giống HoldActiveSessionMigrationTest: chỉ chạy trên cinema_booking_test,
 * mọi DML trong một transaction và ROLLBACK ở tearDown; hàng thử dùng route
 * `w8test.route` nên không đụng dữ liệu khác.
 */
final class IdempotencyLeaseTokenMigrationTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = 'cinema_booking_test';
        $this->pdo = (new Database($config))->pdo();
        $this->assertSame('cinema_booking_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testLeaseTokenColumnShape(): void
    {
        $column = $this->column('lease_token');
        $this->assertNotFalse($column, 'Thiếu cột idempotency_keys.lease_token.');
        $this->assertSame('binary(16)', $column['COLUMN_TYPE']);
        $this->assertSame('YES', $column['IS_NULLABLE']);
        $this->assertNull($column['COLUMN_DEFAULT']);

        $leaseUntil = $this->column('lease_until');
        $this->assertNotFalse($leaseUntil);
        $this->assertSame((int) $leaseUntil['ORDINAL_POSITION'] + 1, (int) $column['ORDINAL_POSITION']);
    }

    public function testLeaseTokenStoresExactSixteenBytes(): void
    {
        $token = random_bytes(16);
        $id = $this->insertKey('w8test-store', 'processing', $token);

        $statement = $this->pdo->prepare('SELECT lease_token FROM idempotency_keys WHERE id = ?');
        $statement->execute([$id]);
        $this->assertSame($token, $statement->fetchColumn());
    }

    public function testCompletedRowWithoutLeaseTokenStillAccepted(): void
    {
        $this->pdo->exec(
            "INSERT INTO idempotency_keys (actor_scope_hash, route, key_hash, request_hash, status, expires_at) "
            . "VALUES (UNHEX(SHA2('w8test-act-done',256)), 'w8test.route', UNHEX(SHA2('w8test-key-done',256)), "
            . "UNHEX(SHA2('w8test-req-done',256)), 'completed', UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)"
        );
        $id = (int) $this->pdo->lastInsertId();

        $statement = $this->pdo->prepare('SELECT lease_token FROM idempotency_keys WHERE id = ?');
        $statement->execute([$id]);
        $this->assertNull($statement->fetchColumn());
    }

    /** @return array<string,mixed>|false */
    private function column(string $name): array|false
    {
        $statement = $this->pdo->prepare(
            "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'idempotency_keys' AND COLUMN_NAME = ?"
        );
        $statement->execute([$name]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function insertKey(string $tag, string $status, string $leaseToken): int
    {
        $this->pdo->prepare(
            'INSERT INTO idempotency_keys
                (actor_scope_hash, route, key_hash, request_hash, status, lease_until, lease_token, expires_at)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 30 SECOND, ?, UTC_TIMESTAMP(6) + INTERVAL 1 DAY)'
        )->execute([
            hash('sha256', $tag . '-act', true),
            'w8test.route',
            hash('sha256', $tag . '-key', true),
            hash('sha256', $tag . '-req', true),
            $status,
            $leaseToken,
        ]);
        return (int) $this->pdo->lastInsertId();
    }
}
