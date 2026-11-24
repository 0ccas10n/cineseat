<?php

declare(strict_types=1);

namespace App\Tests\Unit\Database;

use Database\Seeders\SeedGuard;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SeedGuardTest extends TestCase
{
    // Danh sách bảng đợt 1 lấy từ hợp đồng của bin/seed.php.
    private const TABLES = ['cinemas', 'genres', 'movie_genres', 'movies', 'roles', 'rooms', 'seat_types', 'seats'];

    public function test_assert_env_refuses_production_without_connection(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be one of dev|test');
        SeedGuard::assertEnv('production');
    }

    public function test_assert_env_accepts_dev_and_test(): void
    {
        SeedGuard::assertEnv('dev');
        SeedGuard::assertEnv('test');
        $this->expectNotToPerformAssertions();
    }

    public function test_refuses_env_production(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects($this->never())->method('getDatabaseName');
        $db->expects($this->never())->method('scalar');
        $db->expects($this->never())->method('select');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("CINEMA_APP_ENV must be one of dev|test; got 'production'.");
        SeedGuard::assert($db, 'production');
    }

    public function test_refuses_forbidden_database_name(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('getDatabaseName')->willReturn('cinema_booking');
        $db->expects($this->never())->method('scalar');
        $db->expects($this->never())->method('select');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to seed against forbidden database: cinema_booking.');
        SeedGuard::assert($db, 'test');
    }

    public function test_refuses_wrong_actual_database(): void
    {
        $db = $this->connection('cinema_booking');
        $db->expects($this->never())->method('select');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            "Actual database on connection is 'cinema_booking', expected 'cinema_booking_test'. Refusing to seed."
        );
        SeedGuard::assert($db, 'test');
    }

    public function test_refuses_missing_tables(): void
    {
        $db = $this->connection('cinema_booking_test');
        $db->expects($this->once())->method('select')->with('SHOW TABLES', [], false)
            ->willReturn($this->tableRows(array_slice(self::TABLES, 0, -1)));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Schema not ready. Missing: seats. Run: php bin/migrate.php up');
        SeedGuard::assert($db, 'test');
    }

    public function test_passes_on_test_db(): void
    {
        $db = $this->connection('cinema_booking_test');
        $db->expects($this->once())->method('select')->with('SHOW TABLES', [], false)
            ->willReturn($this->tableRows(self::TABLES));

        SeedGuard::assert($db, 'test');
    }

    private function connection(string $actualDatabase): ConnectionInterface&MockObject
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('getDatabaseName')->willReturn('cinema_booking_test');
        // Xác minh DB thực qua PDO ghi, kể cả với connection có replica đọc.
        $db->expects($this->once())->method('scalar')->with('SELECT DATABASE()', [], false)
            ->willReturn($actualDatabase);

        return $db;
    }

    /** @param list<string> $tables */
    private function tableRows(array $tables): array
    {
        return array_map(
            static fn (string $table): object => (object) ['Tables_in_cinema_booking_test' => $table],
            $tables
        );
    }
}
