<?php

declare(strict_types=1);

namespace App\Tests\Feature\Models;

use App\Models\Model;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class ModelDatetimeTest extends ModelTestCase
{
    public function test_datetime6_round_trip_keeps_microseconds(): void
    {
        $model = $this->saveSession(CarbonImmutable::parse('2026-06-01 12:00:00.123456', 'UTC'));

        $stored = DB::selectOne('SELECT expires_at FROM user_sessions WHERE id = ?', [$model->getKey()]);

        self::assertSame('2026-06-01 12:00:00.123456', $stored->expires_at);
        self::assertSame('2026-06-01 12:00:00.123456', $model->fresh()->expires_at->format('Y-m-d H:i:s.u'));
    }

    public function test_read_write_is_utc_regardless_of_app_timezone(): void
    {
        self::assertSame('Asia/Ho_Chi_Minh', date_default_timezone_get());

        $model = $this->saveSession(CarbonImmutable::parse('2026-06-01 19:00:00.123456', 'Asia/Ho_Chi_Minh'));
        $stored = DB::selectOne('SELECT expires_at FROM user_sessions WHERE id = ?', [$model->getKey()]);

        self::assertSame('2026-06-01 12:00:00.123456', $stored->expires_at);

        $expiresAt = $model->fresh()->expires_at;
        self::assertSame('2026-06-01T12:00:00.123456Z', $expiresAt->toIso8601ZuluString('microsecond'));
        self::assertContains($expiresAt->getTimezone()->getName(), ['UTC', '+00:00']);
    }

    #[DataProvider('overflowedDatetimeStrings')]
    public function test_rejects_overflowed_datetime_string(string $value): void
    {
        $model = $this->newSession();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($value);

        $model->expires_at = $value;
    }

    public static function overflowedDatetimeStrings(): array
    {
        return [
            'with microseconds' => ['2026-13-01 12:00:00.123456'],
            'without microseconds' => ['2026-13-01 12:00:00'],
        ];
    }

    public function test_epoch_zero_is_stored_as_utc_epoch(): void
    {
        $model = $this->saveSession(0);

        $stored = DB::selectOne('SELECT expires_at FROM user_sessions WHERE id = ?', [$model->getKey()]);

        self::assertSame('1970-01-01 00:00:00.000000', $stored->expires_at);
    }

    public function test_fresh_timestamps_are_utc(): void
    {
        $model = $this->saveSession(CarbonImmutable::parse('2026-06-01 12:00:00.123456', 'UTC'));

        $stored = DB::selectOne(
            'SELECT created_at, ABS(TIMESTAMPDIFF(MICROSECOND, created_at, UTC_TIMESTAMP(6))) AS drift
             FROM user_sessions WHERE id = ?',
            [$model->getKey()],
        );

        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}\z/', $stored->created_at);
        self::assertLessThanOrEqual(5_000_000, $stored->drift);
    }

    public function test_query_binding_converts_to_utc_and_keeps_microseconds(): void
    {
        $stored = $this->connection->selectOne('SELECT CAST(? AS DATETIME(6)) AS v', [
            CarbonImmutable::parse('2026-06-01 19:00:00.123456', 'Asia/Ho_Chi_Minh'),
        ]);

        self::assertSame('2026-06-01 12:00:00.123456', $stored->v);
        self::assertTrue($this->connection instanceof \App\Database\UtcMySqlConnection);
    }

    public function test_guard_checks_transaction_pdo(): void
    {
        self::assertSame($this->transactionPdo, $this->connection->getPdo());
        self::assertTrue($this->transactionPdo->inTransaction());
        self::assertSame(1, $this->connection->transactionLevel());
    }

    private function saveSession(CarbonImmutable|int $expiresAt): Model
    {
        $model = $this->newSession();
        $model->sid_hash = random_bytes(32);
        $model->expires_at = $expiresAt;
        $model->save();

        return $model;
    }

    private function newSession(): Model
    {
        return new class extends Model {
            protected $table = 'user_sessions';

            protected $casts = ['expires_at' => 'immutable_datetime'];
        };
    }
}
