<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Core\AppContext;
use App\Core\Router;
use App\Http\Controllers\Public\ConcessionController;
use App\Http\Controllers\Public\HomeController;
use App\Http\Controllers\Public\ShowtimeSeatController;
use App\Tests\Feature\Models\ModelTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** Mã trạng thái, 404/405 và header của các route công khai đã chuyển sang Laravel. */
final class PublicHttpContractTest extends ModelTestCase
{
    private const HOST = 'http://localhost';

    public static function movedPages(): iterable
    {
        yield 'home' => ['/', HomeController::class];
        yield 'movie' => ['/movies', HomeController::class];
        yield 'seat page' => ['/showtimes/seats', ShowtimeSeatController::class];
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

    public function test_head_movie_page_returns_200(): void
    {
        $this->call('HEAD', '/movies?slug=' . $this->createMovie())->assertOk();
    }

    public function test_seat_routes_accept_head_and_api_is_served_by_laravel(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/showtime-seats', 'GET'));

        $this->assertSame(ShowtimeSeatController::class, $route->getControllerClass());
        // Id không tồn tại: HEAD đi tới controller Laravel và nhận đúng mã của handler.
        $this->call('HEAD', '/showtimes/seats?showtime_id=9223372036854775807')->assertNotFound();
        $this->call('HEAD', '/api/showtime-seats?showtime_id=9223372036854775807')->assertNotFound();
    }

    public static function movedApis(): iterable
    {
        yield 'seat api' => ['/api/showtime-seats'];
        yield 'concessions' => ['/api/concessions'];
    }

    #[DataProvider('movedApis')]
    public function test_moved_api_routes_keep_json_405_with_allow(string $path): void
    {
        $response = $this->post($path)->assertStatus(405)
            ->assertHeader('Content-Type', 'application/json; charset=utf-8')
            ->assertHeader('Allow', 'GET');

        $this->assertSame('{"ok":false,"error":"method_not_allowed"}', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /** Chỉ `/movies/` được duyệt đổi hành vi (Q-P5-14); ba path còn lại vẫn 404 như Router cũ. */
    public function test_trailing_slash_on_other_moved_paths_stays_404(): void
    {
        // Test client cắt `/` cuối path của URL tương đối: phải dùng URL tuyệt đối kèm query.
        foreach ([self::HOST . '/api/concessions/?v=1', self::HOST . '/api/showtime-seats/?showtime_id=1'] as $uri) {
            $response = $this->get($uri)->assertNotFound();
            $this->assertSame('{"ok":false,"error":"not_found"}', $response->getContent(), $uri);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $uri);
        }

        $page = (string) $this->get(self::HOST . '/showtimes/seats/?showtime_id=1')->assertNotFound()->getContent();
        $this->assertStringContainsString('<nav class="navbar', $page);
        $this->assertStringContainsString('<h2>Không tìm thấy trang</h2>', $page);
    }

    public function test_delete_concessions_is_json_405_through_kernel(): void
    {
        $response = $this->delete('/api/concessions')->assertStatus(405)->assertHeader('Allow', 'GET');

        $this->assertSame('{"ok":false,"error":"method_not_allowed"}', $response->getContent());
    }

    /** Kỳ vọng viết tay theo controller cũ: giữ Unicode nhưng vẫn escape `/` (khác API ghế). */
    public function test_concession_json_bytes_match_legacy(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/concessions', 'GET'));
        $this->assertSame(ConcessionController::class, $route->getControllerClass());

        $sku = 'p5-' . bin2hex(random_bytes(4));
        DB::table('concessions')->insert([
            ['sku' => $sku . '-b', 'name' => 'Bắp phô mai', 'price_vnd' => 45000, 'is_active' => 1,
                'image_path' => '/assets/img/bap.png'],
            ['sku' => $sku . '-a', 'name' => 'Ắp caramel', 'price_vnd' => 0, 'is_active' => 1, 'image_path' => null],
            ['sku' => $sku . '-c', 'name' => 'Ngừng bán', 'price_vnd' => 1, 'is_active' => 0, 'image_path' => null],
        ]);
        $ids = DB::table('concessions')->where('sku', 'like', $sku . '%')->pluck('id', 'sku');

        $response = $this->get('/api/concessions')->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=utf-8');

        $this->assertSame(
            '{"ok":true,"concessions":[{"id":' . $ids[$sku . '-a'] . ',"sku":"' . $sku . '-a","name":"Ắp caramel",'
                . '"price_vnd":0,"image_path":null},{"id":' . $ids[$sku . '-b'] . ',"sku":"' . $sku . '-b",'
                . '"name":"Bắp phô mai","price_vnd":45000,"image_path":"\\/assets\\/img\\/bap.png"}]}',
            $response->getContent()
        );
        $this->call('HEAD', '/api/concessions')->assertOk();
    }

    public function test_trailing_slash_reaches_movie_page(): void
    {
        $slug = $this->createMovie();

        $this->get(self::HOST . '/movies/?slug=' . $slug)->assertOk()->assertSee('P5 Contract');
        $this->assertSame('/movies/', $this->app['request']->getPathInfo(), 'Request phải còn `/` cuối.');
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

    private function createMovie(): string
    {
        $slug = 'p5-contract-' . bin2hex(random_bytes(4));
        DB::table('movies')->insert([
            'slug' => $slug, 'title' => 'P5 Contract', 'duration_minutes' => 100, 'status' => 'published',
        ]);

        return $slug;
    }
}
