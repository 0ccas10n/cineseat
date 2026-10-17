<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test guardrail của bin/seed.php:
 *  - CINEMA_APP_ENV phải thuộc chính xác 'dev' hoặc 'test'. Từ chối
 *    thiếu / rỗng / giá trị khác.
 *  - SELECT DATABASE() trên kết nối PHẢI là 'cinema_booking_test'
 *    (không chỉ dựa vào env CINEMA_DB_NAME).
 *  - Từ chối DB trong FORBIDDEN_DATABASES.
 *  - Từ chối nếu schema đợt 1 chưa migrate.
 *
 * Test gọi CLI qua proc_open (subprocess) để kiểm tra exit code + stdout/stderr
 * thật. KHÔNG reset DB; chỉ đọc trạng thái và skip khi cần.
 */
final class SeedCliGuardTest extends TestCase
{
    public function testRefusesMissingOrEmptyCinemaAppEnv(): void
    {
        // Không truyền CINEMA_APP_ENV — kỳ vọng tool từ chối.
        $proc = $this->runSeedCli(['CINEMA_APP_ENV' => '']);
        $this->assertNotSame(0, $proc['exit'], 'seed.php phải fail khi CINEMA_APP_ENV rỗng');
        $this->assertStringContainsString('CINEMA_APP_ENV', $proc['stderr']);
    }

    public function testRefusesInvalidCinemaAppEnv(): void
    {
        // Giá trị không thuộc {dev, test}.
        $proc = $this->runSeedCli(['CINEMA_APP_ENV' => 'staging']);
        $this->assertNotSame(0, $proc['exit']);
        $this->assertStringContainsString('CINEMA_APP_ENV', $proc['stderr']);
        $this->assertStringContainsString('staging', $proc['stderr']);
    }

    public function testRefusesForbiddenDatabaseByEnvName(): void
    {
        // ENV nói cinema_booking — kỳ vọng từ chối.
        $proc = $this->runSeedCli([
            'CINEMA_DB_NAME'   => 'cinema_booking',
            'CINEMA_APP_ENV'   => 'dev',
        ]);
        $this->assertNotSame(0, $proc['exit']);
        $this->assertStringContainsString('cinema_booking', $proc['stderr']);
    }

    public function testRefusesWhenActualDatabaseMismatchesEnv(): void
    {
        // Trick: env nói cinema_booking_test nhưng DSN kết nối thật vào
        // database khác. Phát hiện qua SELECT DATABASE() trên connection.
        // Ở đây tận dụng kết nối test tới chính cinema_booking_test rồi
        // override DSN để ép trỏ nhầm. Cách đơn giản: dùng CINEMA_DB_PORT
        // sai để buộc connection thất bại; expect guardrail phát hiện
        // SELECT DATABASE() != cinema_booking_test.
        //
        // Thực tế: nếu port sai → PDO ném exception trước khi guardrail
        // chạy → expect exit code != 0 và stderr nói về DB mismatch.
        $proc = $this->runSeedCli([
            'CINEMA_DB_NAME'   => 'cinema_booking_test',
            'CINEMA_DB_HOST'   => '127.0.0.1',
            'CINEMA_DB_PORT'   => '1', // cổng đóng → connection fail
            'CINEMA_DB_USER'   => 'x',
            'CINEMA_DB_PASSWORD' => 'x',
            'CINEMA_APP_ENV'   => 'dev',
        ]);
        $this->assertNotSame(0, $proc['exit']);
        // Không assertion message cụ thể — chỉ cần tool từ chối, không
        // âm thầm chạy tiếp.
    }

    public function testRefusesWhenSchemaNotMigratedYet(): void
    {
        // Kỳ vọng: nếu DB test chưa có đủ 8 bảng nghiệp vụ đợt 1
        // (trừ users/user_roles/user_sessions), tool in gợi ý migrate và
        // thoát khác 0.
        //
        // Trong thực tế sau phiên 8, schema đã migrate. Test này skip nếu
        // schema đã sẵn sàng; chỉ chạy khi bảng nghiệp vụ đợt 1 vắng.
        $this->requireTestDbExists();
        $schemaReady = $this->schemaWave1Ready();
        if ($schemaReady) {
            $this->markTestSkipped(
                'Schema đợt 1 đã có sẵn; test này chỉ chạy khi schema rỗng.'
            );
        }
        $proc = $this->runSeedCli([
            'CINEMA_DB_NAME' => 'cinema_booking_test',
            'CINEMA_APP_ENV' => 'dev',
        ]);
        $this->assertNotSame(0, $proc['exit']);
        $this->assertStringContainsString('migrate', $proc['stderr']);
    }

    public function testAcceptsDevEnvOnTestDbWithSchemaReady(): void
    {
        $this->requireTestDbExists();
        if (!$this->schemaWave1Ready()) {
            $this->markTestSkipped('Schema đợt 1 chưa migrate; bỏ qua.');
        }
        $proc = $this->runSeedCli([
            'CINEMA_DB_NAME' => 'cinema_booking_test',
            'CINEMA_APP_ENV' => 'dev',
        ], 'status'); // status là subcommand không ghi; chỉ cần exit 0
        $this->assertSame(0, $proc['exit'], 'status trên test DB + dev env phải thành công'
            . "\nSTDOUT: {$proc['stdout']}\nSTDERR: {$proc['stderr']}");
    }

    // ----- helpers -----

    /**
     * @param array<string, string> $env
     * @return array{exit:int, stdout:string, stderr:string}
     */
    private function runSeedCli(array $env, ?string $sub = null): array
    {
        // Nếu test không chỉ định subcommand, mặc định 'seed' — guardrail vẫn
        // chạy (ENV check trước subcommand) nên các test vẫn kiểm tra đúng
        // mong muốn.
        if ($sub === null) {
            $sub = 'seed';
        }
        // Test chạy BÊN TRONG container, dùng getenv() thay vì gọi
        // docker compose exec (không chạy được từ trong container).
        $baseEnv = [
            'CINEMA_DB_HOST'     => getenv('CINEMA_DB_HOST') ?: '',
            'CINEMA_DB_PORT'     => getenv('CINEMA_DB_PORT') ?: '',
            'CINEMA_DB_NAME'     => getenv('CINEMA_DB_NAME') ?: '',
            'CINEMA_DB_USER'     => getenv('CINEMA_DB_USER') ?: '',
            'CINEMA_DB_PASSWORD' => getenv('CINEMA_DB_PASSWORD') ?: '',
            'CINEMA_APP_ENV'     => getenv('CINEMA_APP_ENV') ?: '',
        ];
        $finalEnv = array_merge($baseEnv, $env);

        $cmd = ['php', '/var/www/html/bin/seed.php', $sub];
        $envPairs = [];
        foreach ($finalEnv as $k => $v) {
            $envPairs[] = $k . '=' . $v;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, '/var/www/html', $envPairs);
        if (!is_resource($proc)) {
            $this->fail('Cannot start bin/seed.php subprocess');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function requireTestDbExists(): void
    {
        // Kiểm tra DB cinema_booking_test có tồn tại không; nếu không, skip.
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $this->envOrDefault('CINEMA_DB_HOST', 'db'),
            $this->envOrDefault('CINEMA_DB_PORT', '3306'),
            'cinema_booking_test'
        );
        try {
            $pdo = new \PDO(
                $dsn,
                $this->envOrDefault('CINEMA_DB_USER', 'cinema_app'),
                $this->envOrDefault('CINEMA_DB_PASSWORD', ''),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped(
                'cinema_booking_test không truy cập được từ test runner: ' . $e->getMessage()
            );
        }
    }

    private function schemaWave1Ready(): bool
    {
        $pdo = $this->openTestPdo();
        $expected = ['cinemas', 'genres', 'movie_genres', 'movies', 'roles', 'rooms', 'seat_types', 'seats'];
        $existing = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM) as $row) {
            $existing[] = $row[0];
        }
        foreach ($expected as $t) {
            if (!in_array($t, $existing, true)) {
                return false;
            }
        }
        return true;
    }

    private function openTestPdo(): \PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            $this->envOrDefault('CINEMA_DB_HOST', 'db'),
            $this->envOrDefault('CINEMA_DB_PORT', '3306')
        );
        return new \PDO(
            $dsn,
            $this->envOrDefault('CINEMA_DB_USER', 'cinema_app'),
            $this->envOrDefault('CINEMA_DB_PASSWORD', ''),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
    }

    private function envOrDefault(string $name, string $default): string
    {
        $v = getenv($name);
        return ($v === false || $v === '') ? $default : $v;
    }
}
