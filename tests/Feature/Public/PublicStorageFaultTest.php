<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\DispatchesHttp;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Lỗi `execute()` thật của PDO trên từng truy vấn: 503 đúng của route, log không lộ SQL. */
final class PublicStorageFaultTest extends TestCase
{
    use DispatchesHttp;

    private FaultInjectingPdo $pdo;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $this->assertSame('cinema_booking_test', $config['name']);
        $uuid = getenv('CINEMA_VERIFY_SERVER_UUID');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', (string) $uuid);
        $this->pdo = new FaultInjectingPdo(
            'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['name']
                . ';charset=utf8mb4',
            $config['user'],
            $config['password']
        );
        $this->assertSame(
            ['cinema_booking_test', $uuid],
            $this->pdo->query('SELECT DATABASE(), @@server_uuid')->fetch(PDO::FETCH_NUM)
        );
        $this->assertTrue($this->pdo->beginTransaction());
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->assertTrue($this->pdo->rollBack());
        }
    }

    public static function failingQueries(): iterable
    {
        yield 'danh sách phim' => ['/', '/from `movies`/', '[home] DB failure: '];
        yield 'tra phim' => ['/movies', '/from `movies`/', '[movies.detail] DB failure: '];
        // Phim đã tìm thấy, lỗi ở câu đọc lịch chiếu.
        yield 'lịch chiếu' => ['/movies', '/from `showtimes`/', '[movies.detail] DB failure: '];
        yield 'trang ghế, tra suất' => ['/showtimes/seats', '/from `showtimes`/', '[showtime.seats] DB failure: '];
    }

    #[DataProvider('failingQueries')]
    public function test_storage_failure_returns_route_specific_503(string $path, string $query, string $prefix): void
    {
        $params = match ($path) {
            '/movies' => ['slug' => $this->createMovie()],
            '/showtimes/seats' => ['showtime_id' => '1'],
            default => [],
        };
        $this->pdo->failExecute($query, 1, 2006);

        [$response, $log] = $this->dispatchWithLog($path, $params);

        $this->assertSame(1, $this->pdo->executeCount($query), 'Lỗi phải đúng ở truy vấn định tiêm.');
        $this->assertSame(503, $response->getStatus());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertStringContainsString('<h2>Service Unavailable</h2>', $response->getBody());
        $this->assertStringNotContainsString('injected', $response->getBody());
        $this->assertStringContainsString($prefix, $log);
        $this->assertStringNotContainsString('injected', $log);
        $this->assertStringNotContainsString('select', $log);
    }

    public function test_seat_api_storage_failure_is_json_503_with_log(): void
    {
        $this->pdo->failExecute('/from `showtimes`/', 1, 2006);

        [$response, $log] = $this->dispatchWithLog('/api/showtime-seats', ['showtime_id' => '1']);

        $this->assertSame(503, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('{"ok":false,"error":"service_unavailable"}', $response->getBody());
        $this->assertStringContainsString('[showtime.seats.api] DB failure: ', $log);
        $this->assertStringNotContainsString('injected', $log);
    }

    public function test_concession_503_body_and_log(): void
    {
        $this->pdo->failExecute('/from `concessions`/', 1, 2006);

        [$response, $log] = $this->dispatchWithLog('/api/concessions');

        $this->assertSame(503, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('{"ok":false,"error":"service_unavailable"}', $response->getBody());
        $this->assertStringContainsString('[concessions.list] unavailable: ', $log);
        $this->assertStringNotContainsString('injected', $log);
        $this->assertStringNotContainsString('select', $log);
    }

    /** API ngoài `web` không chạm bảng `sessions`, nên bảng này hỏng thì API vẫn trả lời bình thường. */
    public function test_api_stays_200_when_sessions_table_unavailable(): void
    {
        $this->pdo->failExecute('/`sessions`/', 99, 2006);

        $showtimeId = $this->createBookableShowtime();

        [$response] = $this->dispatchWithLog('/api/showtime-seats', ['showtime_id' => (string) $showtimeId]);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('{"ok":true,"showtime_id":' . $showtimeId . ',"seats":[]}', $response->getBody());
        $this->assertSame(0, $this->pdo->executeCount('/`sessions`/'));
    }

    public function test_session_failure_on_html_page_uses_global_503(): void
    {
        $this->pdo->failExecute('/from `sessions`/', 1, 2006);

        [$response] = $this->dispatchWithLog('/');

        $this->assertSame(503, $response->getStatus());
        $this->assertSame('no-referrer', $response->getHeaders()['Referrer-Policy'] ?? null);
        $this->assertStringContainsString('no-store', $response->getHeaders()['Cache-Control'] ?? '');
        $this->assertStringContainsString('Dịch vụ tạm thời không sẵn sàng', $response->getBody());
    }

    /**
     * @param array<string,string> $query
     * @return array{0:Response,1:string}
     */
    private function dispatchWithLog(string $path, array $query = []): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'p5-log-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->dispatchLegacy(Request::forTest('GET', $path, $query), $this->pdo);
        } finally {
            ini_set('error_log', (string) $previous);
            $content = (string) file_get_contents($log);
            unlink($log);
        }

        return [$response, $content];
    }

    private function createBookableShowtime(): int
    {
        $slug = $this->createMovie();
        $movieId = (int) $this->pdo->query('SELECT id FROM movies WHERE slug = ' . $this->pdo->quote($slug))->fetchColumn();
        $this->pdo->prepare(
            "INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
             VALUES (?, 'P5 Fault', 'Test', 'Asia/Ho_Chi_Minh', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['PF-' . bin2hex(random_bytes(4))]);
        $this->pdo->prepare(
            "INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active,
                                created_at, updated_at)
             VALUES (?, 'F1', 'F1', 1, 1, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([(int) $this->pdo->lastInsertId()]);
        $this->pdo->prepare(
            "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until, sales_open_at,
                                    sales_close_at, movie_title_snapshot, duration_minutes_snapshot, status,
                                    created_at, updated_at)
             VALUES (?, ?, UTC_TIMESTAMP(6) + INTERVAL 2 HOUR, UTC_TIMESTAMP(6) + INTERVAL 4 HOUR,
                     UTC_TIMESTAMP(6) + INTERVAL 5 HOUR, UTC_TIMESTAMP(6) - INTERVAL 1 HOUR,
                     UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, 'P5 Fault', 100, 'open',
                     UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([$movieId, (int) $this->pdo->lastInsertId()]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createMovie(): string
    {
        $slug = 'p5-fault-' . bin2hex(random_bytes(4));
        $this->pdo->prepare(
            "INSERT INTO movies (slug, title, duration_minutes, status, created_at, updated_at)
             VALUES (?, 'P5 Fault', 100, 'published', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([$slug]);

        return $slug;
    }
}
