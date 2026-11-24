<?php

declare(strict_types=1);

namespace App\Tests\Integration\Destructive;

use App\Tests\Support\DestructiveDatabaseTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/** @group destructive */
final class SeederTest extends TestCase
{
    use DestructiveDatabaseTrait;

    // Khóa nghiệp vụ dùng để so sánh fixture giữa hai lần tạo DB độc lập.
    private const NATURAL_KEYS = [
        'roles' => ['code'],
        'cinemas' => ['code'],
        'seat_types' => ['code'],
        'rooms' => ['cinema_code', 'code'],
        'seats' => ['cinema_code', 'room_code', 'code'],
        'movies' => ['slug'],
        'genres' => ['name'],
        'movie_genres' => ['movie_slug', 'genre_name'],
    ];

    public function test_seeders_idempotent_twice(): void
    {
        $this->artisanOk('migrate');
        $this->artisanOk('db:seed', ['--force']);

        $snapshot = $this->snapshot();
        $timestamps = $this->timestamps();
        $this->assertSame([
            'roles' => 3,
            'cinemas' => 1,
            'seat_types' => 2,
            'rooms' => 2,
            'seats' => 126,
            'movies' => 3,
            'genres' => 3,
            'movie_genres' => 4,
        ], array_map('count', $snapshot));
        $this->assertSame(['R1' => 80, 'R2' => 46], array_count_values(array_column($snapshot['seats'], 'room_code')));
        $inactive = $this->pdo()->query('SELECT COUNT(*) FROM seats WHERE is_active = 0')->fetchColumn();
        $this->assertSame(1, (int) $inactive);

        $this->artisanOk('db:seed', ['--force']);
        $this->assertSame($snapshot, $this->snapshot());
        $this->assertSame($timestamps, $this->timestamps());
    }

    public function test_laravel_seed_matches_legacy_seed(): void
    {
        $migrate = $this->cli([PHP_BINARY, 'bin/migrate.php', 'up'], ['CINEMA_APP_ENV' => 'test']);
        $this->assertSame(0, $migrate['exit'], $this->describe($migrate));
        $seed = $this->cli([PHP_BINARY, 'bin/seed.php', 'seed'], ['CINEMA_APP_ENV' => 'dev']);
        $this->assertSame(0, $seed['exit'], $this->describe($seed));
        $legacy = $this->snapshot();
        $timestamps = $this->timestamps();

        $this->artisanOk('cinema:baseline-mark');
        $this->artisanOk('migrate');
        $this->artisanOk('db:seed', ['--force']);
        $this->assertSame($legacy, $this->snapshot());
        $this->assertSame($timestamps, $this->timestamps());

        $this->resetDatabase();
        $this->artisanOk('migrate');
        $this->artisanOk('db:seed', ['--force']);
        $this->assertSame($legacy, $this->snapshot());
    }

    public function test_seed_keeps_existing_seat_at_fixture_coordinates(): void
    {
        $this->artisanOk('migrate');
        $this->artisanOk('db:seed', ['--force']);

        // Mô phỏng mã ghế do admin tạo lưới bằng Seat::insertGrid.
        $changed = $this->pdo()->exec(
            "UPDATE seats s JOIN rooms r ON r.id = s.room_id
             SET s.code = 'A1'
             WHERE r.code = 'R1' AND s.row_index = 1 AND s.col_index = 1"
        );
        $this->assertSame(1, $changed);
        $snapshot = $this->snapshot();
        $timestamps = $this->timestamps();

        $this->artisanOk('db:seed', ['--force']);
        $after = $this->snapshot();
        $this->assertSame($snapshot, $after);
        $this->assertSame($timestamps, $this->timestamps());
        $this->assertSame(80, array_count_values(array_column($after['seats'], 'room_code'))['R1'] ?? 0);
        $this->assertNotContains('R1-1-1', array_column($after['seats'], 'code'));
    }

    public function test_seed_refuses_env_before_connecting(): void
    {
        // cli() luôn gắn host/port DB thật. Process này trỏ tới cổng loopback không phục vụ MySQL nên không ghi DB.
        $run = $this->runProcess(
            [PHP_BINARY, 'artisan', 'db:seed', '--no-interaction', '--force'],
            [
                'CINEMA_APP_ENV' => 'production',
                'CINEMA_DB_HOST' => '127.0.0.1',
                'CINEMA_DB_PORT' => '1',
            ]
        );
        $output = $run['stdout'] . $run['stderr'];
        $this->assertFalse($run['timedOut'], $this->describe($run));
        $this->assertNotSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('must be one of dev|test', $output, $this->describe($run));
        $this->assertStringNotContainsString('SQLSTATE', $output, $this->describe($run));
        $this->assertStringNotContainsString('Connection refused', $output, $this->describe($run));
    }

    public function test_seed_guard_refuses_production_env(): void
    {
        // Migrate với env test trước khi đổi CINEMA_APP_ENV của process seed sang production.
        $this->artisanOk('migrate');

        foreach ([
            [],
            ['--class=Database\\Seeders\\RoleSeeder'],
            ['--class=Database\\Seeders\\DevCatalogSeeder'],
        ] as $arguments) {
            $run = $this->cli(
                [PHP_BINARY, 'artisan', 'db:seed', '--no-interaction', '--force', ...$arguments],
                ['CINEMA_APP_ENV' => 'production']
            );
            $this->assertNotSame(0, $run['exit'], $this->describe($run));
            $this->assertStringContainsString(
                'must be one of dev|test',
                $run['stdout'] . $run['stderr'],
                $this->describe($run)
            );
            foreach (array_keys(self::NATURAL_KEYS) as $table) {
                $this->assertSame(0, $this->countRows($table), "Seeder đã ghi vào {$table}");
            }
        }
    }

    /** @param list<string> $arguments */
    private function artisanOk(string $command, array $arguments = []): void
    {
        $run = $this->cli(
            [PHP_BINARY, 'artisan', $command, '--no-interaction', ...$arguments],
            ['CINEMA_APP_ENV' => 'test']
        );
        $this->assertSame(0, $run['exit'], $this->describe($run));
    }

    private function snapshot(): array
    {
        $snapshot = $this->fixtureRows();
        foreach ($snapshot as $table => $rows) {
            foreach (array_keys($rows) as $key) {
                unset($snapshot[$table][$key]['created_at'], $snapshot[$table][$key]['updated_at']);
            }
        }

        return $snapshot;
    }

    private function timestamps(): array
    {
        $timestamps = [];
        foreach ($this->fixtureRows() as $table => $rows) {
            $timestamps[$table] = [];
            foreach ($rows as $key => $row) {
                $timestamps[$table][$key] = ['created_at' => $row['created_at']];
                if ($table !== 'movie_genres') {
                    $timestamps[$table][$key]['updated_at'] = $row['updated_at'];
                }
            }
        }

        return $timestamps;
    }

    private function fixtureRows(): array
    {
        $result = [];
        foreach (self::NATURAL_KEYS as $table => $columns) {
            $sql = match ($table) {
                'rooms' => 'SELECT r.*, c.code AS cinema_code FROM rooms r JOIN cinemas c ON c.id = r.cinema_id',
                'seats' => 'SELECT s.*, c.code AS cinema_code, r.code AS room_code, t.code AS seat_type_code
                    FROM seats s JOIN rooms r ON r.id = s.room_id JOIN cinemas c ON c.id = r.cinema_id
                    JOIN seat_types t ON t.id = s.seat_type_id',
                'movie_genres' => 'SELECT mg.*, m.slug AS movie_slug, g.name AS genre_name
                    FROM movie_genres mg JOIN movies m ON m.id = mg.movie_id JOIN genres g ON g.id = mg.genre_id',
                default => "SELECT * FROM `{$table}`",
            };

            $result[$table] = [];
            foreach ($this->pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                unset(
                    $row['id'],
                    $row['cinema_id'],
                    $row['room_id'],
                    $row['seat_type_id'],
                    $row['movie_id'],
                    $row['genre_id']
                );
                $values = array_map(static fn (string $column): string => $row[$column], $columns);
                $key = json_encode($values, JSON_THROW_ON_ERROR);
                $this->assertArrayNotHasKey($key, $result[$table], "Trùng khóa nghiệp vụ của {$table}");
                $result[$table][$key] = $row;
            }
            ksort($result[$table], SORT_STRING);
        }

        return $result;
    }
}
