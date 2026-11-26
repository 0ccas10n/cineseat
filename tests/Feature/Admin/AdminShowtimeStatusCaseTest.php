<?php

declare(strict_types=1);

namespace App\Tests\Feature\Admin;

use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Trạng thái lệch hoa thường (`DRAFT`) qua được CHECK vì collation `ai_ci` (follow-up P5): route quản trị
 * giữ nguyên chuỗi thô, từ chối thao tác bằng mã nghiệp vụ và không bao giờ 500.
 * Fixture commit thật (service tự mở transaction) và được dọn theo id.
 */
final class AdminShowtimeStatusCaseTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    private bool $identityVerified = false;

    /** @var array{cookie:string,token:string} */
    private array $admin;

    /** @var array<string,int> id fixture theo bảng, tạo theo thứ tự cha trước con */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();
        $this->identityVerified = true;

        $userId = $this->seedUserFixture('admin-case-' . bin2hex(random_bytes(12)) . '@example.com', roleCode: 'admin');
        $this->trackUserId($userId);
        $session = $this->loginCookie($userId, $this->authPdo());
        $this->trackSessionId($session['visitorId']);
        $this->admin = ['cookie' => $session['cookie'], 'token' => $session['token']];
        $this->seedShowtime('DRAFT');
    }

    protected function tearDown(): void
    {
        if (!$this->identityVerified) {
            return;
        }
        foreach (['showtimes', 'movies', 'rooms', 'cinemas'] as $table) {
            if (isset($this->ids[$table])) {
                $this->authPdo()->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$this->ids[$table]]);
            }
        }
        $this->cleanupTracked();
    }

    public function test_status_with_other_case_is_returned_raw_by_list_and_detail(): void
    {
        $id = $this->ids['showtimes'];

        $detail = $this->send('GET', '/api/admin/showtimes/detail?showtime_id=' . $id);
        $this->assertSame(200, $detail->getStatusCode());
        $this->assertSame('DRAFT', $this->json($detail)['showtime']['status']);

        $list = $this->send('GET', '/api/admin/showtimes?per_page=100');
        $this->assertSame(200, $list->getStatusCode());
        $statuses = array_column($this->json($list)['items'], 'status', 'id');
        $this->assertSame('DRAFT', $statuses[$id] ?? null);
    }

    public function test_status_with_other_case_rejects_writes_without_500(): void
    {
        $id = (string) $this->ids['showtimes'];
        $before = $this->row('showtimes');

        $this->assertError(
            $this->send('POST', '/api/admin/showtimes/publish', ['showtime_id' => $id]),
            409,
            'inconsistent_showtime_state'
        );
        $this->assertError(
            $this->send('POST', '/api/admin/showtimes/cancel', ['showtime_id' => $id]),
            409,
            'showtime_not_cancellable'
        );
        $this->assertError(
            $this->send('POST', '/api/admin/showtimes/update', [
                'showtime_id' => $id,
                'expected_updated_at' => '2030-01-01T00:00:00.000000Z',
                'starts_at' => '2032-01-01T10:00:00Z',
                'sales_open_at' => '2030-12-01T10:00:00Z',
                'sales_close_at' => '2032-01-01T09:00:00Z',
                'format' => '2D',
                'language' => 'vi',
                'cleanup_minutes' => '15',
            ]),
            409,
            'showtime_not_editable'
        );

        $movie = $this->row('movies');
        $archive = $this->send('POST', '/api/admin/movies/archive', [
            'movie_id' => (string) $this->ids['movies'],
            'expected_updated_at' => '2030-01-01T00:00:00.000000Z',
        ]);
        $this->assertSame(409, $archive->getStatusCode());
        $this->assertSame('movie_has_active_showtimes', $this->json($archive)['error']);

        $this->assertSame($before, $this->row('showtimes'));
        $this->assertSame($movie, $this->row('movies'));
    }

    private function seedShowtime(string $status): void
    {
        $pdo = $this->authPdo();
        $tag = bin2hex(random_bytes(6));
        $pdo->prepare('INSERT INTO cinemas (code, name, address, is_active) VALUES (?, ?, ?, 1)')
            ->execute(['case-c-' . $tag, 'Case Test', 'addr']);
        $this->ids['cinemas'] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
                       VALUES (?, ?, ?, 1, 1, 1, 1)')
            ->execute([$this->ids['cinemas'], 'case-r-' . $tag, 'Room ' . $tag]);
        $this->ids['rooms'] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO movies (slug, title, duration_minutes, status, updated_at)
                       VALUES (?, ?, 120, "published", "2030-01-01 00:00:00.000000")')
            ->execute(['case-m-' . $tag, 'Phim ' . $tag]);
        $this->ids['movies'] = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until, sales_open_at,
                                    sales_close_at, movie_title_snapshot, duration_minutes_snapshot,
                                    cleanup_minutes, layout_version, format, language, status, updated_at)
             VALUES (?, ?, "2031-06-01 10:00:00", "2031-06-01 12:00:00", "2031-06-01 12:15:00",
                     "2031-05-01 10:00:00", "2031-06-01 09:00:00", ?, 120, 15, 1, "2D", "vi", ?,
                     "2030-01-01 00:00:00.000000")'
        )->execute([$this->ids['movies'], $this->ids['rooms'], 'Phim ' . $tag, $status]);
        $this->ids['showtimes'] = (int) $pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function row(string $table): array
    {
        $statement = $this->authPdo()->prepare("SELECT * FROM {$table} WHERE id = ?");
        $statement->execute([$this->ids[$table]]);

        return (array) $statement->fetch(\PDO::FETCH_ASSOC);
    }

    /** @param array<string,string> $body */
    private function send(string $method, string $uri, array $body = []): Response
    {
        $app = $this->bootLegacyApp($this->authPdo());
        $request = Request::create(
            $uri,
            $method,
            $body,
            ['cinema_session' => $this->admin['cookie']],
            [],
            ['HTTP_X_CSRF_TOKEN' => $this->admin['token']]
        );
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->rememberLegacySession($app['session']->driver()->getId());
        $this->releaseLegacyApp($app);

        return $response;
    }

    /** @return array<string,mixed> */
    private function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertError(Response $response, int $status, string $error): void
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($error, $this->json($response)['error']);
    }
}
