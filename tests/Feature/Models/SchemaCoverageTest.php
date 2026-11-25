<?php

declare(strict_types=1);

namespace App\Tests\Feature\Models;

use App\Enums\BookingStatus;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\ShowtimeSeatStatus;
use App\Enums\ShowtimeStatus;
use App\Enums\TicketStatus;
use App\Models;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

// Đối chiếu hợp đồng của model với metadata của schema verify.
final class SchemaCoverageTest extends ModelTestCase
{
    private const MODELS = [
        'audit_logs' => Models\AuditLog::class,
        'booking_access_tokens' => Models\BookingAccessToken::class,
        'booking_concessions' => Models\BookingConcession::class,
        'booking_items' => Models\BookingItem::class,
        'bookings' => Models\Booking::class,
        'cinemas' => Models\Cinema::class,
        'concessions' => Models\Concession::class,
        'genres' => Models\Genre::class,
        'idempotency_keys' => Models\IdempotencyKey::class,
        'movies' => Models\Movie::class,
        'payment_notifications' => Models\PaymentNotification::class,
        'payment_reviews' => Models\PaymentReview::class,
        'payment_transactions' => Models\PaymentTransaction::class,
        'price_rules' => Models\PriceRule::class,
        'refunds' => Models\Refund::class,
        'roles' => Models\Role::class,
        'rooms' => Models\Room::class,
        'seat_holds' => Models\SeatHold::class,
        'seat_types' => Models\SeatType::class,
        'seats' => Models\Seat::class,
        'showtime_seats' => Models\ShowtimeSeat::class,
        'showtimes' => Models\Showtime::class,
        'tickets' => Models\Ticket::class,
        'user_sessions' => Models\UserSession::class,
        'users' => Models\User::class,
    ];

    private const RETIRED = ['auth_rate_limits', 'outbox_messages', 'schema_migrations'];
    private const PIVOTS = ['movie_genres', 'user_roles'];
    private const FRAMEWORK = ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];
    private const EXEMPT_FKS = ['fk_booking_items_showtime_seat'];

    public function test_every_business_table_has_exactly_one_model(): void
    {
        $tables = $this->connection->table('information_schema.TABLES')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_TYPE', 'BASE TABLE')
            ->whereNotIn('TABLE_NAME', [...self::RETIRED, ...self::PIVOTS, ...self::FRAMEWORK])
            ->pluck('TABLE_NAME')->all();

        self::assertEqualsCanonicalizing(array_keys(self::MODELS), $tables);
        self::assertCount(25, array_unique(self::MODELS));
        foreach (self::MODELS as $table => $class) {
            self::assertSame($table, (new $class())->getTable());
        }
    }

    public function test_every_foreign_key_has_belongs_to(): void
    {
        $keys = $this->connection->table('information_schema.KEY_COLUMN_USAGE')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', array_keys(self::MODELS))
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->get(['TABLE_NAME', 'CONSTRAINT_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME']);

        self::assertNotEmpty($keys);
        $exemptKeys = $keys->whereIn('CONSTRAINT_NAME', self::EXEMPT_FKS);
        self::assertSame(self::EXEMPT_FKS, $exemptKeys->pluck('CONSTRAINT_NAME')->unique()->values()->all());
        self::assertTrue($exemptKeys->where('REFERENCED_COLUMN_NAME', 'id')->isEmpty());

        $keysByTable = $keys->whereNotIn('CONSTRAINT_NAME', self::EXEMPT_FKS)->groupBy('TABLE_NAME');
        self::assertNotEmpty($keysByTable);
        foreach (self::MODELS as $table => $class) {
            $expected = [];
            foreach ($keysByTable->get($table, collect())->groupBy('CONSTRAINT_NAME') as $name => $columns) {
                $idReferences = $columns->where('REFERENCED_COLUMN_NAME', 'id');
                self::assertCount(1, $idReferences, $name);
                $fk = $idReferences->first();
                $expected[] = "{$fk->COLUMN_NAME}:{$fk->REFERENCED_TABLE_NAME}:{$fk->REFERENCED_COLUMN_NAME}";
            }

            $model = new $class();
            $actual = [];
            foreach ((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();
                if (!$type instanceof ReflectionNamedType || $type->getName() !== BelongsTo::class) {
                    continue;
                }

                $relation = $method->invoke($model);
                $actual[] = $relation->getForeignKeyName() . ':' . $relation->getRelated()->getTable()
                    . ':' . $relation->getOwnerKeyName();
            }

            self::assertEqualsCanonicalizing($expected, $actual, $table);
        }
    }

    public function test_casts_follow_column_types(): void
    {
        $enums = [
            'bookings.status' => BookingStatus::class,
            'payment_transactions.status' => PaymentStatus::class,
            'seat_holds.status' => HoldStatus::class,
            'showtime_seats.status' => ShowtimeSeatStatus::class,
            'showtimes.status' => ShowtimeStatus::class,
            'tickets.state' => TicketStatus::class,
        ];
        $uncast = [];
        $checkedCasts = [];
        $columns = $this->columns()->get(['TABLE_NAME', 'COLUMN_NAME', 'DATA_TYPE', 'COLUMN_TYPE'])->groupBy('TABLE_NAME');
        $this->assertColumnsCoverAllModels($columns);

        foreach (self::MODELS as $table => $class) {
            $casts = (new $class())->getCasts();
            foreach ($columns[$table] as $column) {
                $name = $column->COLUMN_NAME;
                $field = "$table.$name";
                if (in_array($column->DATA_TYPE, ['date', 'time'], true)) {
                    self::assertArrayNotHasKey($name, $casts, $field);
                    $uncast[] = $field;
                }

                $expected = match (true) {
                    isset($enums[$field]) => $enums[$field],
                    $column->COLUMN_TYPE === 'datetime(6)' => 'immutable_datetime',
                    str_ends_with($name, '_vnd') => 'integer',
                    $column->COLUMN_TYPE === 'tinyint(1)' => 'boolean',
                    $column->DATA_TYPE === 'json' => 'array',
                    default => null,
                };
                if ($expected !== null) {
                    self::assertSame($expected, $casts[$name] ?? null, $field);
                    $checkedCasts[$expected][] = $field;
                }
            }
        }

        foreach ($enums as $field => $enum) {
            self::assertSame([$field], $checkedCasts[$enum] ?? [], $enum);
        }
        foreach (['immutable_datetime', 'integer', 'boolean', 'array'] as $cast) {
            self::assertNotSame([], $checkedCasts[$cast] ?? [], $cast);
        }
        foreach (['movies.release_date', 'price_rules.local_start_time', 'price_rules.local_end_time'] as $field) {
            self::assertContains($field, $uncast);
        }
    }

    public function test_binary_columns_and_password_hidden(): void
    {
        $columns = $this->columns()->get(['TABLE_NAME', 'COLUMN_NAME', 'DATA_TYPE'])->groupBy('TABLE_NAME');
        $this->assertColumnsCoverAllModels($columns);
        $binaryColumns = [];

        foreach (self::MODELS as $table => $class) {
            $hidden = (new $class())->getHidden();
            foreach ($columns[$table] as $column) {
                $name = $column->COLUMN_NAME;
                if (in_array($column->DATA_TYPE, ['binary', 'varbinary'], true) || str_ends_with($column->DATA_TYPE, 'blob')) {
                    self::assertContains($name, $hidden, "$table.$name");
                    $binaryColumns[] = "$table.$name";
                }
            }
        }
        self::assertNotSame([], $binaryColumns);
        self::assertContains('password_hash', (new Models\User())->getHidden());
    }

    public function test_generated_columns_guarded(): void
    {
        // Chỉ xét biểu thức có tồn tại nên dấu nháy đã escape trong biểu thức không ảnh hưởng.
        $generated = $this->columns()->where('GENERATION_EXPRESSION', '<>', '')
            ->orderBy('TABLE_NAME')->get(['TABLE_NAME', 'COLUMN_NAME']);
        $fields = $generated->map(static fn ($column) => "{$column->TABLE_NAME}.{$column->COLUMN_NAME}")->all();
        self::assertEqualsCanonicalizing(['seat_holds.active_session_id', 'payment_transactions.active_booking_id'], $fields);

        foreach ($generated as $column) {
            $class = self::MODELS[$column->TABLE_NAME];
            $model = new $class();
            self::assertContains($column->COLUMN_NAME, $model->getGuarded());
            self::assertFalse($model->isFillable($column->COLUMN_NAME));
        }
    }

    public function test_timestamps_match_columns(): void
    {
        $columns = $this->columns()->get(['TABLE_NAME', 'COLUMN_NAME'])->groupBy('TABLE_NAME');
        $this->assertColumnsCoverAllModels($columns);

        foreach (self::MODELS as $table => $class) {
            $expected = $columns[$table]->contains('COLUMN_NAME', 'updated_at') ? 'updated_at' : null;
            self::assertSame($expected, (new $class())->getUpdatedAtColumn(), $table);
        }
    }

    private function columns(): Builder
    {
        return $this->connection->table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', array_keys(self::MODELS));
    }

    private function assertColumnsCoverAllModels(Collection $columns): void
    {
        self::assertEqualsCanonicalizing(array_keys(self::MODELS), $columns->keys()->all());
    }
}
