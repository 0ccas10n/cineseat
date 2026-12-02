<?php

declare(strict_types=1);

namespace App\Tests\Integration\Demo;

use App\Services\Demo\DemoDataSeeder;
use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * `cinema:demo-seed` trên DB verify: từ chối khi thiếu mật khẩu, sai tên database hoặc sai môi trường;
 * chạy hai lần không đổi số dòng. Dọn theo khóa tự nhiên của dữ liệu demo và so số dòng mọi bảng với trước test.
 */
final class DemoSeedCommandTest extends TestCase
{
    private const DATABASE = 'cinema_booking_test';
    private const PASSWORD = 'demo-pass-for-tests';

    /** @var array<string,int> */
    private array $before = [];
    private string|false $oldEnvironment = false;
    private string|false $oldPassword = false;

    protected function setUp(): void
    {
        parent::setUp();
        VerifyDatabaseIdentity::assert(DB::connection()->getPdo());
        $this->assertSame(0, $this->demoRowCount(), 'DB verify đã có dữ liệu demo; dừng để không xóa nhầm.');
        $this->before = $this->tableCounts();
        $this->oldEnvironment = getenv('CINEMA_APP_ENV');
        $this->oldPassword = getenv('CINEMA_DEMO_PASSWORD');
        putenv('CINEMA_DEMO_PASSWORD=' . self::PASSWORD);
    }

    protected function tearDown(): void
    {
        try {
            $this->purgeDemoRows();
            $this->assertSame($this->before, $this->tableCounts(), 'Dọn demo phải đưa số dòng về như trước test.');
        } finally {
            $this->restoreEnv('CINEMA_APP_ENV', $this->oldEnvironment);
            $this->restoreEnv('CINEMA_DEMO_PASSWORD', $this->oldPassword);
            parent::tearDown();
        }
    }

    public function test_refuses_missing_password_wrong_database_and_production(): void
    {
        putenv('CINEMA_DEMO_PASSWORD');
        $this->assertSame(2, Artisan::call('cinema:demo-seed', ['--database' => self::DATABASE]));

        putenv('CINEMA_DEMO_PASSWORD=' . self::PASSWORD);
        $this->assertSame(1, Artisan::call('cinema:demo-seed', ['--database' => 'cinema_booking']));
        $this->assertSame(1, Artisan::call('cinema:demo-seed'));

        putenv('CINEMA_APP_ENV=production');
        $this->assertSame(1, Artisan::call('cinema:demo-seed', ['--database' => self::DATABASE]));

        $this->assertSame(0, $this->demoRowCount());
        $this->assertSame($this->before, $this->tableCounts());
    }

    public function test_password_shorter_than_eight_is_refused(): void
    {
        putenv('CINEMA_DEMO_PASSWORD=short');
        $this->assertSame(2, Artisan::call('cinema:demo-seed', ['--database' => self::DATABASE]));
        $this->assertSame(0, $this->demoRowCount());
    }

    public function test_seed_builds_the_demo_catalog_and_second_run_changes_nothing(): void
    {
        putenv('CINEMA_APP_ENV=test');
        $this->assertSame(0, Artisan::call('cinema:demo-seed', ['--database' => self::DATABASE]), Artisan::output());
        $after = $this->tableCounts();

        $this->assertSame(4, $this->scalar("SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.test'"));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id WHERE u.email = 'admin@demo.test' AND r.code = 'admin'"));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id WHERE u.email = 'staff@demo.test' AND r.code = 'staff'"));
        $this->assertSame(4, $this->scalar("SELECT COUNT(*) FROM movies WHERE status = 'published' AND title IN (" . $this->quoted(array_column(DemoDataSeeder::MOVIES, 0)) . ')'));
        $this->assertSame(2, $this->scalar("SELECT COUNT(*) FROM cinemas WHERE code LIKE 'DEMO-%'"));
        $this->assertSame(4, $this->scalar("SELECT COUNT(*) FROM rooms r JOIN cinemas c ON c.id = r.cinema_id WHERE c.code LIKE 'DEMO-%'"));
        $this->assertSame(4, $this->scalar("SELECT COUNT(*) FROM price_rules p JOIN cinemas c ON c.id = p.cinema_id WHERE c.code LIKE 'DEMO-%'"));
        $this->assertSame(4, $this->scalar("SELECT COUNT(*) FROM concessions WHERE sku LIKE 'DEMO-%'"));

        $expectedShowtimes = 4 * DemoDataSeeder::DAYS * count(DemoDataSeeder::SLOTS);
        $this->assertSame($expectedShowtimes, $this->scalar("SELECT COUNT(*) FROM showtimes s JOIN rooms r ON r.id = s.room_id JOIN cinemas c ON c.id = r.cinema_id WHERE c.code LIKE 'DEMO-%' AND s.status = 'open' AND s.starts_at > UTC_TIMESTAMP()"));
        // Mỗi phòng có hàng VIP và đúng một ghế bị khóa; suất đã publish mang đủ ghế.
        $this->assertSame(4, $this->scalar("SELECT COUNT(DISTINCT s.room_id) FROM seats s JOIN seat_types t ON t.id = s.seat_type_id JOIN rooms r ON r.id = s.room_id JOIN cinemas c ON c.id = r.cinema_id WHERE c.code LIKE 'DEMO-%' AND t.code = 'vip'"));
        $this->assertSame(4, $this->scalar("SELECT COUNT(*) FROM seats s JOIN rooms r ON r.id = s.room_id JOIN cinemas c ON c.id = r.cinema_id WHERE c.code LIKE 'DEMO-%' AND s.is_active = 0"));
        $this->assertSame(0, $this->scalar("SELECT COUNT(*) FROM showtimes s JOIN rooms r ON r.id = s.room_id JOIN cinemas c ON c.id = r.cinema_id WHERE c.code LIKE 'DEMO-%' AND NOT EXISTS (SELECT 1 FROM showtime_seats x WHERE x.showtime_id = s.id)"));

        $exit = Artisan::call('cinema:demo-seed', ['--database' => self::DATABASE]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertSame($after, $this->tableCounts(), 'Chạy lần hai không được đổi số dòng.');
        $this->assertStringContainsString('users=0 movies=0 cinemas=0 rooms=0 price_rules=0 concessions=0 showtimes=0', $output);
    }

    private function demoRowCount(): int
    {
        return $this->scalar("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.test') + (SELECT COUNT(*) FROM cinemas WHERE code LIKE 'DEMO-%') + (SELECT COUNT(*) FROM movies WHERE title IN (" . $this->quoted(array_column(DemoDataSeeder::MOVIES, 0)) . ")) + (SELECT COUNT(*) FROM concessions WHERE sku LIKE 'DEMO-%')");
    }

    private function purgeDemoRows(): void
    {
        $db = DB::connection();
        $cinemas = "(SELECT id FROM cinemas WHERE code LIKE 'DEMO-%')";
        $rooms = "(SELECT id FROM rooms WHERE cinema_id IN {$cinemas})";
        $showtimes = "(SELECT id FROM showtimes WHERE room_id IN {$rooms})";
        foreach ([
            "DELETE FROM showtime_seats WHERE showtime_id IN {$showtimes}",
            "DELETE FROM showtimes WHERE room_id IN {$rooms}",
            "DELETE FROM seats WHERE room_id IN {$rooms}",
            "DELETE FROM rooms WHERE cinema_id IN {$cinemas}",
            "DELETE FROM price_rules WHERE cinema_id IN {$cinemas}",
            "DELETE FROM cinemas WHERE code LIKE 'DEMO-%'",
            'DELETE FROM movies WHERE title IN (' . $this->quoted(array_column(DemoDataSeeder::MOVIES, 0)) . ')',
            "DELETE FROM concessions WHERE sku LIKE 'DEMO-%'",
            "DELETE FROM user_roles WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@demo.test')",
            "DELETE FROM users WHERE email LIKE '%@demo.test'",
        ] as $sql) {
            $db->statement($sql);
        }
    }

    /** @return array<string,int> */
    private function tableCounts(): array
    {
        $counts = [];
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = (string) array_values((array) $row)[0];
            $counts[$table] = (int) DB::scalar("SELECT COUNT(*) FROM `{$table}`");
        }
        ksort($counts);

        return $counts;
    }

    private function scalar(string $sql): int
    {
        return (int) DB::scalar($sql);
    }

    /** @param list<string> $values */
    private function quoted(array $values): string
    {
        return implode(',', array_map(fn (string $v) => DB::connection()->getPdo()->quote($v), $values));
    }

    private function restoreEnv(string $name, string|false $value): void
    {
        $value === false ? putenv($name) : putenv("{$name}={$value}");
    }
}
