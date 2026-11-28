<?php

declare(strict_types=1);

namespace App\Tests\Feature\Http;

use App\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Method router không biết (`PROPFIND`…) không khớp cả fallback: framework tự trả 405 trước mọi guard, nên
 * response không được liệt kê method. Request không tới nhóm `web`, không ghi phiên.
 */
final class UnknownMethodTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function paths(): iterable
    {
        foreach (['/', '/nope', '/admin/x', '/api/admin/movies', '/api/staff/checkins', '/account/x',
            '/api/holds', '/payments/fake/pay', '/health'] as $path) {
            yield "$path route thường" => [$path, false];
            yield "$path route cache" => [$path, true];
        }
    }

    #[DataProvider('paths')]
    public function test_unknown_method_is_405_without_allow(string $path, bool $cached): void
    {
        if ($cached) {
            $router = $this->app['router'];
            $router->setCompiledRoutes($router->getRoutes()->compile());
        }

        $response = $this->call('PROPFIND', $path);

        $response->assertStatus(405)->assertHeaderMissing('Allow')->assertHeaderMissing('Set-Cookie');
        $this->assertSame('', $response->getContent());
    }
}
