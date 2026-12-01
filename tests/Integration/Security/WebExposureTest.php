<?php

// O02 (M8b): qua Apache thật của verify stack, không đường dẫn nào ngoài `public/` trả được nội dung file.
// Không bao giờ đưa body vào thông báo lỗi: nếu lộ `.env` thì kết quả test cũng không được chép nó ra.

declare(strict_types=1);

namespace App\Tests\Integration\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebExposureTest extends TestCase
{
    /** Chuỗi chỉ có trong file nguồn, cấu hình, dump hay metadata Git, không có trong trang lỗi của ứng dụng. */
    private const CONTENT_MARKERS = [
        '<?php',
        'declare(strict_types',
        'APP_KEY',
        'CINEMA_DB_PASSWORD',
        'MYSQL_ROOT_PASSWORD',
        '"require"',
        'CREATE TABLE',
        '[core]',
        'ref: refs/',
        'RewriteEngine',
        '<VirtualHost',
        'services:',
        'FROM php:',
    ];

    /** @var list<string> */
    private array $decoys = [];

    /** @return array<string, array{0: string}> */
    public static function forbiddenPaths(): array
    {
        $paths = [
            '/.env', '/.env.example', '/%2eenv', '/.git/config', '/.git/HEAD', '/.gitignore', '/.htaccess',
            '/.dockerignore', '/.claude/settings.local.json',
            '/composer.json', '/composer.lock', '/artisan', '/phpunit.xml', '/compose.yaml', '/AGENTS.md',
            '/TASKS.md', '/app/', '/app/Http/Controllers/UnmatchedController.php', '/bootstrap/app.php',
            '/config/cinema/app.php', '/database/schema/mysql-schema.sql',
            '/database/migrations/2026_10_17_001_init_identity_catalog.up.sql', '/docker/apache/000-default.conf',
            '/docs/runbooks/migration.md', '/routes/web.php', '/scripts/verify_run.sh', '/tests/Integration/',
            '/vendor/autoload.php', '/vendor/composer/installed.json', '/references/', '/research/',
            '/storage/logs/laravel.log', '/public/index.php', '/public/.htaccess', '/backup.sql', '/dump.sql',
            '/cinema_booking_backups/dev.sql',
            // Biến thể thoát khỏi DocumentRoot, gửi nguyên văn (CURLOPT_PATH_AS_IS).
            '/../.env', '/..%2f.env', '/%2e%2e/.env', '/%2e%2e%2f.env', '/.%2e/.env', '/assets/../../.env',
            '/assets/%2e%2e/%2e%2e/.env', '/assets/..%2f..%2f.env', '/index.php/../../.env', '//etc/passwd',
            '/assets/', '/assets/css/',
        ];

        return array_combine($paths, array_map(static fn (string $path): array => [$path], $paths));
    }

    #[DataProvider('forbiddenPaths')]
    public function testPathOutsidePublicIsNotServed(string $path): void
    {
        $response = $this->fetch($path);

        $this->assertContains($response['status'], [400, 403, 404], "{$path} trả {$response['status']}.");
        $this->assertNoContent($path, $response['body'], self::CONTENT_MARKERS);
        $this->assertNoContent($path, $response['body'], ['root:x:0:0']);
    }

    public function testFilesPlacedInStorageAreNotServed(): void
    {
        $root = dirname(__DIR__, 3);
        $sentinel = 'o02-' . bin2hex(random_bytes(12));
        foreach (['storage/logs', 'storage/backup', 'storage/framework/cache'] as $directory) {
            $this->assertTrue(is_dir("{$root}/{$directory}") || mkdir("{$root}/{$directory}", 0775, true));
            $relative = "{$directory}/{$sentinel}.sql";
            $this->decoys[] = "{$root}/{$relative}";
            $this->assertNotFalse(file_put_contents("{$root}/{$relative}", $sentinel . "\n"));

            foreach (["/{$relative}", "/../{$relative}", "/assets/%2e%2e/%2e%2e/{$relative}"] as $path) {
                $response = $this->fetch($path);
                $this->assertContains($response['status'], [400, 403, 404], "{$path} trả {$response['status']}.");
                // Trang 404 không được lặp lại tên file, nên chỉ cần tìm đúng nội dung (tên kèm xuống dòng).
                $this->assertNoContent($path, $response['body'], [$sentinel . "\n"]);
            }
        }
    }

    /** Đối chứng: nếu Apache hỏng thì mọi ca cấm ở trên cũng "đạt". */
    public function testPublicFilesAndHealthAreStillServed(): void
    {
        $health = $this->fetch('/health');
        $this->assertSame(200, $health['status']);

        $asset = $this->fetch('/assets/css/app.css');
        $this->assertSame(200, $asset['status']);
        $this->assertSame(
            hash_file('sha256', dirname(__DIR__, 3) . '/public/assets/css/app.css'),
            hash('sha256', $asset['body'])
        );
    }

    protected function setUp(): void
    {
        if (getenv('CINEMA_VERIFY_STACK') !== '1') {
            $this->markTestSkipped('Chỉ chạy trong verify stack (cần Apache thật).');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->decoys as $decoy) {
            if (is_file($decoy)) {
                unlink($decoy);
            }
        }
        $this->decoys = [];
    }

    /** @param list<string> $markers */
    private function assertNoContent(string $path, string $body, array $markers): void
    {
        foreach ($markers as $marker) {
            $this->assertFalse(str_contains($body, $marker), "{$path} lộ nội dung chứa mốc " . trim($marker) . '.');
        }
    }

    /** @return array{status: int, body: string} */
    private function fetch(string $path): array
    {
        $curl = curl_init('http://127.0.0.1' . $path);
        $this->assertNotFalse($curl);
        curl_setopt_array($curl, [
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($curl);
        $this->assertIsString($body, "{$path}: curl lỗi " . curl_error($curl));

        return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $body];
    }
}
