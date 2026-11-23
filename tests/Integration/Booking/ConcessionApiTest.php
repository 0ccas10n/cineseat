<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

/**
 * `GET /api/concessions` công khai — không rơi vào before-hook session/CSRF của `/api/bookings`.
 *
 * @group integration
 */
final class ConcessionApiTest extends TestCase
{
    use BookingFixtureTrait;

    private const JSON = 'application/json; charset=utf-8';

    /** @var array<string,mixed> */
    private array $appConfig;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('ConcessionApiTest');
    }

    public function testListReturnsOnlyActiveConcessionsSortedByName(): void
    {
        $this->seedConcession(['name' => 'Bắp phô mai', 'price_vnd' => 35000, 'is_active' => 1]);
        $this->seedConcession(['name' => 'Ắp caramel', 'price_vnd' => 30000, 'is_active' => 1]);
        $this->seedConcession(['name' => 'Ngừng bán', 'is_active' => 0]);

        $response = $this->dispatch(Request::forTest('GET', '/api/concessions'));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(self::JSON, $response->getHeaders()['Content-Type'] ?? null);
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($body['ok']);
        $this->assertCount(2, $body['concessions']);
        $this->assertSame('Ắp caramel', $body['concessions'][0]['name']);
        $this->assertSame('Bắp phô mai', $body['concessions'][1]['name']);
        foreach ($body['concessions'] as $row) {
            $this->assertSame(['id', 'sku', 'name', 'price_vnd', 'image_path'], array_keys($row));
        }
    }

    public function testListIsPublicNoSessionRequired(): void
    {
        $response = $this->dispatch(Request::forTest('GET', '/api/concessions'));

        $this->assertSame(200, $response->getStatus());
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    private function dispatch(Request $request): Response
    {
        $context = new AppContext($this->appConfig, new Database(null, $this->pdo));
        $router = new Router();
        (require dirname(__DIR__, 3) . '/routes/legacy.php')($router, $context);
        $result = $router->dispatch($request);
        $this->assertInstanceOf(Response::class, $result);
        return $context->attachSessionCookie($result);
    }
}
