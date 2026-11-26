<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Core\AppContext;
use App\Core\Router;
use App\Http\Controllers\Public\HomeController;
use App\Tests\Feature\Models\ModelTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Mã trạng thái, 404/405/503 và header của các route công khai đã chuyển sang Laravel. */
final class PublicHttpContractTest extends ModelTestCase
{
    private const SECRET = 'SQLSTATE[HY000] secret-db super-secret-password-XYZ';

    public static function movedPages(): iterable
    {
        yield 'home' => ['/', HomeController::class];
        yield 'movie' => ['/movies', HomeController::class];
    }

    #[DataProvider('movedPages')]
    public function test_moved_get_route_is_served_by_laravel_not_bridge(string $path, string $controller): void
    {
        $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));

        $this->assertSame($controller, $route->getControllerClass());
    }

    public function test_head_root_returns_200(): void
    {
        $this->call('HEAD', '/')->assertOk();
    }

    public function test_trailing_slash_reaches_movie_page(): void
    {
        $slug = $this->createMovie();

        $this->get('/movies/?slug=' . $slug)->assertOk()->assertSee('P5 Contract');
    }

    /**
     * `Allow` của 405 HTML đi qua `header()` của SAPI nên không nằm trong response của kernel:
     * kiểm danh sách method ở Router cũ, header thật kiểm khi smoke qua Apache.
     */
    #[DataProvider('movedPages')]
    public function test_moved_routes_keep_405_with_allow(string $path): void
    {
        $body = (string) $this->post($path)->assertStatus(405)->getContent();

        $this->assertStringContainsString('<h2>Phương thức không được phép</h2>', $body);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $body);

        $router = new Router();
        (require base_path('routes/legacy.php'))($router, new AppContext(require base_path('config/cinema/app.php')));
        $this->assertSame(['GET'], array_keys($router->getRoutes()[$path]));
    }

    public function test_unknown_html_path_keeps_both_404_shapes(): void
    {
        $get = (string) $this->get('/khong-co')->assertNotFound()->getContent();
        $post = (string) $this->post('/khong-co')->assertNotFound()->getContent();

        $this->assertStringContainsString('<nav class="navbar', $get);
        $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $post);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $post);
    }

    public function test_missing_movie_returns_fragment_without_layout(): void
    {
        foreach (['/movies', '/movies?slug=khong-ton-tai-p5'] as $uri) {
            $body = (string) $this->get($uri)->assertNotFound()->getContent();

            $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $body, $uri);
            $this->assertStringNotContainsString('<!DOCTYPE html>', $body, $uri);
        }
    }

    public function test_html_content_type_header(): void
    {
        $this->get('/')->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->get('/movies')->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public static function failingQueries(): iterable
    {
        yield 'danh sách phim' => ['/', 'from `movies`', '[home] DB failure: '];
        yield 'tra phim' => ['/movies', 'from `movies`', '[movies.detail] DB failure: '];
        // Phim đã tìm thấy, lỗi ở câu đọc lịch chiếu.
        yield 'lịch chiếu' => ['/movies', 'from `showtimes`', '[movies.detail] DB failure: '];
    }

    #[DataProvider('failingQueries')]
    public function test_storage_failure_returns_route_specific_503(string $path, string $table, string $prefix): void
    {
        $uri = $path === '/movies' ? $path . '?slug=' . $this->createMovie() : $path;
        $this->failQueries($table);

        [$response, $log] = $this->captureLog(fn () => $this->get($uri));

        $response->assertStatus(503)->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $body = (string) $response->getContent();
        $this->assertStringContainsString('<h2>Service Unavailable</h2>', $body);
        $this->assertStringNotContainsString('secret-db', $body);
        $this->assertStringContainsString($prefix, $log);
        $this->assertStringNotContainsString('super-secret-password-XYZ', $log);
        $this->assertStringNotContainsString('select', $log);
    }

    public function test_session_failure_on_html_page_uses_global_503(): void
    {
        $this->failQueries('from `sessions`');

        [$response] = $this->captureLog(fn () => $this->withCookie('cinema_session', str_repeat('a', 40))->get('/'));

        $response->assertStatus(503)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Dịch vụ tạm thời không sẵn sàng', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    private function failQueries(string $fragment): void
    {
        DB::connection('mysql')->beforeExecuting(static function (string $sql, array $bindings) use ($fragment): void {
            if (str_contains($sql, $fragment)) {
                throw new QueryException('mysql', $sql, $bindings, new PDOException(self::SECRET));
            }
        });
    }

    /** @return array{0:mixed,1:string} */
    private function captureLog(callable $request): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'p5-log-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $request();
        } finally {
            ini_set('error_log', (string) $previous);
            $content = (string) file_get_contents($log);
            unlink($log);
        }

        return [$response, $content];
    }

    private function createMovie(): string
    {
        $slug = 'p5-contract-' . bin2hex(random_bytes(4));
        DB::table('movies')->insert([
            'slug' => $slug, 'title' => 'P5 Contract', 'duration_minutes' => 100, 'status' => 'published',
        ]);

        return $slug;
    }
}
