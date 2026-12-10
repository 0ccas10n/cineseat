<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\IdempotencyService;
use App\Contracts\PaymentGateway;
use App\Contracts\Payment\CreateResult;
use App\Contracts\Payment\PaymentRequest;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryResult;
use App\Contracts\Payment\VerifiedNotification;
use App\Contracts\Payment\NotificationOutcome;
use App\Contracts\Payment\GatewayAckResponse;
use App\Services\Payment\FakeGateway;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\DispatchesHttp;
use App\Http\Responses\UnavailableResponse;
use App\Http\Middleware\RequireFakeGateway;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request as HttpRequest;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use PHPUnit\Framework\TestCase;

/** Biên Router thật: session, CSRF, snapshot chỉ đọc và ACK sau commit. */
final class PaymentRoutesTest extends TestCase
{
    use BookingFixtureTrait;
    use DispatchesHttp {
        bootLegacyApp as private bootBaseLegacyApp;
    }

    private ?PaymentGateway $gatewayOverride = null;
    private Database $database;
    private array $config;

    #[DataProvider('sessionStorageFailureRoutes')]
    public function testPaymentSessionStorageFailureIsSharedHtml503(string $method, string $path): void
    {
        $session = $this->session();
        $before = $this->databaseState();
        $fault = $this->faultConnection();
        $fault->failExecute('/from `user_sessions`/i', 1, 1205);
        $request = Request::forTest($method, $path, cookies: ['cinema_session' => $session['secret']]);

        $response = $this->withLegacyEnv($this->legacyEnv(), fn (): Response => $this->dispatchLegacy($request, $fault));

        // Q-P8-6: lỗi lưu trữ phiên ra trang 503 chung cho cả API lẫn trang.
        $this->assertSame(503, $response->getStatus());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame(1, $fault->executeCount('/from `user_sessions`/i'));
        $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame(UnavailableResponse::HTML, $response->getBody());
        $this->assertSame('no-referrer', $response->getHeaders()['Referrer-Policy'] ?? null);
        $this->assertSame($before, $this->databaseState());
    }

    public static function sessionStorageFailureRoutes(): array
    {
        return [
            'return HTML' => ['GET', '/payments/return'],
            'fake page HTML' => ['GET', '/payments/fake/pay'],
            'pay API' => ['POST', '/api/bookings/pay'],
            'status API' => ['GET', '/api/bookings/payment-status'],
        ];
    }

    #[DataProvider('demoResults')]
    public function testGuestPaymentDemoThroughRouterAndSignedPage(string $result): void
    {
        $fx = $this->makeFixture();
        $session = $this->session();
        $post = function (string $path, array $fields) use ($session): Response {
            return $this->dispatch(Request::forTest('POST', $path, post: $fields,
                server: ['HTTP_X_CSRF_TOKEN' => $session['csrf']], cookies: ['cinema_session' => $session['secret']]));
        };
        $held = $this->json($post('/api/holds', [
            'showtime_id' => (string) $fx['showtimeId'],
            'seat_ids' => [(string) $fx['seats'][0], (string) $fx['seats'][1]],
        ]), 201);
        $created = $this->json($post('/api/bookings', [
            'hold_code' => $held['hold']['code'],
            'contact' => ['name' => 'Khách demo HTTP', 'email' => 'demo-http@example.com'],
        ]), 201);
        $code = $created['booking']['code'];
        $paid = $this->json($this->dispatch($this->post(['booking_code' => $code, 'provider' => 'fake'], $session, 'demo-' . $result)), 201);
        parse_str(parse_url($paid['payment']['redirect_url'], PHP_URL_QUERY), $query);
        $beforePage = $this->databaseState();
        $page = $this->dispatch($this->get('/payments/fake/pay', $query, $session));
        $this->assertSame(200, $page->getStatus());
        $this->dispatch($this->get('/payments/return', ['code' => $code, 'provider' => 'fake', 'success' => 'true'], $session));
        $this->assertSame($beforePage, $this->databaseState());
        $this->assertSame('pending_payment', $this->bookingByCode($code)['status']);
        // Đọc chữ ký từ chính HTML server trả, không dựng payload/chữ ký riêng cho demo.
        preg_match_all('/<form\b[^>]*>(.*?)<\/form>/s', $page->getBody(), $forms);
        $fields = [];
        foreach ($forms[1] as $form) {
            preg_match_all('/<input\b[^>]*name="([^"]+)"[^>]*value="([^"]*)"/', $form, $inputs, PREG_SET_ORDER);
            $candidate = [];
            foreach ($inputs as $input) {
                $candidate[$input[1]] = html_entity_decode($input[2], ENT_QUOTES, 'UTF-8');
            }
            if (($candidate['result'] ?? '') === $result) {
                $fields = $candidate;
            }
        }
        $this->assertSame(['merchant_ref', 'amount_vnd', 'result', 'sig'], array_keys($fields));
        $ipn = $this->ipn($fields);
        $this->assertSame(['ok' => true], $this->json($this->dispatch($ipn), 200));
        $status = $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $code], $session)), 200);
        $this->assertSame($result === 'success' ? 'confirmed' : 'pending_payment', $status['booking']['status']);
        $this->assertSame($result === 'success' ? 'succeeded' : 'failed', $status['payment']['status']);
        $booking = $this->bookingByCode($code);
        $items = $this->itemsOf((int) $booking['id']);
        $count = $result === 'success' ? count($items) : 0;
        $this->assertCount(2, $items);
        $this->assertSame($count, $this->countRows('tickets'));
        $this->assertSame($result === 'success' ? 1 : 0, $this->countRows('jobs'));
        $this->assertSame($result === 'success' ? 1 : 0, $this->countRows('booking_access_tokens'));
        $seats = $this->pdo->prepare("SELECT seat_id FROM showtime_seats WHERE booking_id=? AND status='sold' ORDER BY seat_id");
        $seats->execute([$booking['id']]);
        $expected = $result === 'success' ? array_map(static fn(array $item): int => (int) $item['seat_id'], $items) : [];
        $this->assertSame($expected, array_map('intval', $seats->fetchAll(\PDO::FETCH_COLUMN)));
        $counts = [$this->countRows('tickets'), $this->countRows('jobs'), $this->countRows('booking_access_tokens')];
        $this->assertSame(['ok' => true], $this->json($this->dispatch($ipn), 200));
        $this->assertSame($counts, [$this->countRows('tickets'), $this->countRows('jobs'), $this->countRows('booking_access_tokens')]);
    }

    public static function demoResults(): array
    {
        return [['success'], ['fail']];
    }

    public function testPaymentPagesHaveScriptAndHtmlErrorContracts(): void
    {
        [$session, $booking] = $this->fixture();
        $attempt = $this->start($session, $booking);
        parse_str(parse_url($attempt['redirectUrl'], PHP_URL_QUERY), $query);
        foreach ([['/payments/return', ['code' => $booking['code'], 'provider' => 'fake'], 'payment-status'], ['/payments/fake/pay', $query, 'fake-payment']] as [$path, $params, $script]) {
            $page = $this->dispatch($this->get($path, $params, $session));
            $this->assertSame(200, $page->getStatus());
            $this->assertStringContainsString('/assets/js/' . $script . '.js', $page->getBody());
            if ($script === 'payment-status') {
                // Nút hủy trên trang QR: mã suất và token CSRF của phiên được nhúng vào panel.
                $this->assertMatchesRegularExpression('/data-showtime-id="[1-9][0-9]*" data-csrf-token="[^"]{10,}" data-cancel-api="\/api\/bookings\/cancel"/', $page->getBody());
            }
            $missing = $this->dispatch($this->get($path, $params));
            $this->assertSame(401, $missing->getStatus());
            $this->assertStringContainsString('<!DOCTYPE html>', $missing->getBody());
            $this->assertStringContainsString('<main class="container py-4 flex-grow-1">', $missing->getBody());
            $this->assertStringStartsWith('text/html', $missing->getHeaders()['Content-Type']);
            $this->assertSame('no-store', $missing->getHeaders()['Cache-Control']);
            $this->assertStringContainsString('hết phiên', $missing->getBody());
            $this->assertArrayNotHasKey('Set-Cookie', $missing->getHeaders());
        }
    }

    public function testPaymentPageErrorsHideOwnerAndLinkDetailsAndRenderUnavailable(): void
    {
        [$session, $booking] = $this->fixture();
        [$other] = $this->fixture();
        $attempt = $this->start($session, $booking);
        parse_str(parse_url($attempt['redirectUrl'], PHP_URL_QUERY), $query);
        $notOwner = $this->dispatch($this->get('/payments/fake/pay', $query, $other));
        $query['sig'] = 'bad';
        $invalidLink = $this->dispatch($this->get('/payments/fake/pay', $query, $session));
        $missing = $this->dispatch($this->get('/payments/return', ['provider' => 'fake', 'code' => str_repeat('0', 48)], $session));
        foreach ([$notOwner, $invalidLink, $missing] as $response) {
            $this->assertHtmlError($response, 404);
            $this->assertStringContainsString('<!DOCTYPE html>', $response->getBody());
            $this->assertStringContainsString('<main class="container py-4 flex-grow-1">', $response->getBody());
            $this->assertSame($missing->getBody(), $response->getBody());
            $this->assertStringNotContainsString($booking['code'], $response->getBody());
        }
        $this->assertSame('no-referrer', $invalidLink->getHeaders()['Referrer-Policy']);
        parse_str(parse_url($attempt['redirectUrl'], PHP_URL_QUERY), $query);
        $request = $this->get('/payments/fake/pay', $query, $session);
        $fault = $this->faultConnection();
        $fault->failExecute('/from `payment_transactions`/i', 1, 1205);
        $response = $this->dispatchWith($request, $this->gateway(), $fault);
        $this->assertSame(1, $fault->executeCount('/from `payment_transactions`/i'));
        $this->assertHtmlError($response, 503);
        $this->assertStringContainsString('Service Unavailable', $response->getBody());
        $this->assertSame('no-referrer', $response->getHeaders()['Referrer-Policy']);
    }

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->database = new Database(null, $this->pdo);
        $this->config = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->config['app_env'] = 'test';
        $this->config['app_keys'] = 'k1:' . base64_encode(random_bytes(32));
        $this->config['payment'] = ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'http-secret']];
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('PaymentRoutesTest');
    }

    public function testPaymentStatusIsNoStoreAndPerformsNoWrites(): void
    {
        [$session, $booking] = $this->fixture();
        $this->start($session, $booking);
        $before = $this->databaseState();
        $response = $this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $session));
        $body = $this->json($response, 200);
        $this->assertSame('pending_payment', $body['booking']['status']);
        $this->assertSame(['code', 'status', 'provider'], array_keys($body['payment']));
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        $this->assertSame($before, $this->databaseState());
    }

    public function testPaymentStatusRequiresOwnerIncludingGuestSession(): void
    {
        [$session, $booking] = $this->fixture();
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']])), 401);
        [$other] = $this->fixture();
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $other)), 404);
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => ['bad']], $session)), 422);
        $user = $this->makeCustomer();
        // Đăng nhập trên chính visitor của khách (thay rotateSession cũ).
        $rotated = $this->loginCookie($user['userId'], $this->pdo, $session['id']);
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $session)), 401);
        $session['secret'] = $rotated['cookie'];
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $session)), 200);
    }

    public function testReturnCannotConfirmFromBrowserSuccessFlag(): void
    {
        $beforeUnsupported = $this->databaseState();
        foreach (['vnpay', 'payos', 'momo'] as $provider) {
            $this->assertHtmlError($this->dispatch($this->get('/payments/return', ['provider' => $provider, 'code' => str_repeat('a', 48)])), 404);
        }
        $this->assertSame($beforeUnsupported, $this->databaseState());
        [$session, $booking] = $this->fixture();
        $before = $this->databaseState();
        $response = $this->dispatch($this->get('/payments/return', ['provider' => 'fake', 'code' => $booking['code'], 'success' => 'true', 'amount' => '1'], $session));
        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('data-booking-code="' . $booking['code'] . '"', $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame($before, $this->databaseState());
        $this->assertSame(404, $this->dispatch($this->get('/payments/return', ['provider' => 'vnpay', 'code' => $booking['code']], $session))->getStatus());
    }

    public function testReturnPageReadsBookingForPayos(): void
    {
        [$session, $booking] = $this->fixture();
        $this->config['payment']['enabled_providers'] = ['fake', 'payos'];
        $this->config['payment']['payos'] = [
            'client_id' => 'routes-client', 'api_key' => 'routes-api-key', 'checksum_key' => 'routes-checksum',
            'return_base_url' => 'http://localhost:8080', 'max_amount_vnd' => '10000',
        ];
        $before = $this->databaseState();

        // payOS tự nối `code=00` và các tham số của nó vào URL quay về.
        $response = $this->dispatch($this->get('/payments/return', [
            'provider' => 'payos', 'booking' => $booking['code'], 'code' => '00', 'id' => 'abc123',
            'cancel' => 'true', 'status' => 'CANCELLED', 'orderCode' => '1',
        ], $session));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertStringContainsString('data-booking-code="' . $booking['code'] . '"', $response->getBody());
        $this->assertStringContainsString('data-provider="payos"', $response->getBody());
        // Đường dự phòng của checkout.js dùng `code` như các cổng khác.
        $fallback = $this->dispatch($this->get('/payments/return', ['provider' => 'payos', 'code' => $booking['code']], $session));
        $this->assertSame(200, $fallback->getStatus(), $fallback->getBody());
        // Cổng khác không đọc `booking`: thiếu `code` ra trang 404 chung của trang này.
        $this->assertSame(404, $this->dispatch($this->get(
            '/payments/return',
            ['provider' => 'fake', 'booking' => $booking['code']],
            $session
        ))->getStatus());
        $this->assertSame($before, $this->databaseState());
    }

    public function testPayosReturnMiddlewareDropsEveryGatewayParameter(): void
    {
        $request = \Illuminate\Http\Request::create(
            '/payments/return?provider=payos&booking=abc&code=00&id=x&cancel=false&status=PAID&orderCode=1'
        );

        (new \App\Http\Middleware\HideGatewayReturnQuery())->handle(
            $request,
            static fn () => new \Symfony\Component\HttpFoundation\Response()
        );

        // `code` ở đây là mã của payOS, không phải mã đơn.
        $this->assertSame(['provider' => 'payos', 'booking' => 'abc'], $request->query->all());
        $this->assertSame('http://localhost/payments/return?booking=abc&provider=payos', $request->fullUrl());
    }

    public function testReturnAndFakePageAreReadOnly(): void
    {
        [$session, $booking] = $this->fixture();
        $attempt = $this->start($session, $booking);
        parse_str(parse_url($attempt['redirectUrl'], PHP_URL_QUERY), $query);
        $before = $this->databaseState();
        $response = $this->dispatch($this->get('/payments/fake/pay', $query, $session));
        $this->assertSame(200, $response->getStatus());
        $this->assertSame('no-referrer', $response->getHeaders()['Referrer-Policy'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertStringContainsString('/api/payments/fake/ipn', $response->getBody());
        $this->assertStringNotContainsString('http-secret', $response->getBody());
        $this->assertSame($before, $this->databaseState());
    }

    public function testSessionExpiryDoesNotCreateReplacementGuest(): void
    {
        [$session, $booking] = $this->fixture();
        $this->pdo->prepare('UPDATE user_sessions SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')->execute([$session['id']]);
        $before = $this->databaseState();
        foreach (['/api/bookings/payment-status', '/payments/return', '/payments/fake/pay'] as $path) {
            $response = $this->dispatch($this->get($path, ['code' => $booking['code'], 'provider' => 'fake'], $session));
            $this->assertSame(401, $response->getStatus());
            $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
        }
        $this->assertSame($before, $this->databaseState());
    }

    public function testStatusAndHomeDoNotRequirePaymentEncryptionKeyInDevelopment(): void
    {
        [$session, $booking] = $this->fixture();
        $this->config['app_keys'] = '';
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $session)), 200);
        foreach (['/', '/health'] as $path) {
            $this->assertSame(200, $this->dispatch($this->get($path))->getStatus());
        }
    }

    public function testFakeRoutesNotRegisteredInProduction(): void
    {
        $this->config['app_env'] = 'production';
        $this->config['payment']['enabled_providers'] = [];
        foreach ([['GET', '/payments/fake/pay'], ['POST', '/api/payments/fake/ipn']] as [$method, $path]) {
            $response = $this->dispatch(Request::forTest($method, $path));
            $this->assertSame(404, $response->getStatus(), $path);
            $this->assertArrayNotHasKey('Allow', $response->getHeaders(), $path);
        }
        $this->withLegacyEnv($this->legacyEnv(), function (): void {
            $app = $this->bootLegacyApp($this->pdo);
            foreach ([['GET', '/payments/fake/pay'], ['POST', '/api/payments/fake/ipn']] as [$method, $path]) {
                $route = $app['router']->getRoutes()->match(HttpRequest::create($path, $method));
                // Route luôn đăng ký; cổng tắt thì middleware chuyển request cho Router cũ.
                $this->assertContains(RequireFakeGateway::class, $route->gatherMiddleware(), $path);
            }
            $this->releaseLegacyApp($app);
        });
    }

    public function testPayRequiresSessionCsrfAndOwner(): void
    {
        [$session, $booking] = $this->fixture();
        $post = ['booking_code' => $booking['code'], 'provider' => 'fake'];
        $this->json($this->dispatch($this->post($post)), 401);
        $bad = $session;
        $bad['csrf'] = 'bad';
        $this->json($this->dispatch($this->post($post, $bad)), 403);
        [$other] = $this->fixture();
        $this->json($this->dispatch($this->post($post, $other)), 404);
        $this->assertSame(0, $this->countRows('payment_transactions'));
    }

    public function testPayRejectsForbiddenFields(): void
    {
        [$session, $booking] = $this->fixture();
        foreach (['amount', 'amount_vnd', 'status', 'user_id', 'redirect_url'] as $field) {
            $this->json($this->dispatch($this->post(['booking_code' => $booking['code'], 'provider' => 'fake', $field => 'x'], $session, 'forbidden-key')), 400);
        }
        $this->assertSame(0, $this->countRows('idempotency_keys'));
        $this->assertSame(0, $this->countRows('payment_transactions'));
    }

    public function testPaySameKeyReplaysWithoutSecondCreate(): void
    {
        [$session, $booking] = $this->fixture();
        $post = ['booking_code' => $booking['code'], 'provider' => 'fake'];
        $first = $this->json($this->dispatch($this->post($post, $session, 'same-key-123')), 201);
        $response = $this->dispatch($this->post($post, $session, 'same-key-123'));
        $second = $this->json($response, 200);
        $this->assertSame($first, $second);
        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame(1, $this->countRows('payment_transactions'));
        $this->assertSame(1, $this->countRows('idempotency_keys'));
    }

    public function testPayKeyConflictAndInProgressAre409(): void
    {
        [$session, $booking] = $this->fixture();
        [$otherSession, $otherBooking] = $this->fixture();
        $post = ['booking_code' => $booking['code'], 'provider' => 'fake'];
        $idempotency = new IdempotencyService(LaravelConnection::on($this->database->pdo()));
        $idempotency->claim(IdempotencyService::sessionScope($session['id']), 'POST /api/bookings/pay', 'in-progress-key', IdempotencyService::hashPayload($post));
        $this->json($this->dispatch($this->post($post, $session, 'in-progress-key')), 409);
        $this->json($this->dispatch($this->post($post, $session, 'conflict-key')), 201);
        $this->json($this->dispatch($this->post(['booking_code' => $otherBooking['code'], 'provider' => 'fake'], $session, 'conflict-key')), 409);
        $this->json($this->dispatch($this->post($post, $session, 'another-key')), 409);
        $this->assertSame(1, $this->countRows('payment_transactions'));
    }

    public function testPayLostCreateAckReplaysCreatingAndNeverCreatesAgain(): void
    {
        [$session, $booking] = $this->fixture();
        $fault = $this->faultConnection();
        $fault->failNextCommit('rollback_then_throw', static function (\PDO $pdo) use ($booking): bool {
            $q = $pdo->prepare("SELECT COUNT(*) FROM payment_transactions p JOIN bookings b ON b.id=p.booking_id WHERE b.public_code=? AND p.status='pending'");
            $q->execute([$booking['code']]);
            return (int) $q->fetchColumn() === 1;
        });
        $calls = 0;
        $gateway = $this->gateway(function (PaymentRequest $request) use (&$calls): CreateResult {
            $calls++;
            return (new FakeGateway('http-secret'))->createPayment($request);
        });
        $request = $this->post(['booking_code' => $booking['code'], 'provider' => 'fake'], $session, 'lost-create-key');
        $this->json($this->dispatchWith($request, $gateway, $fault), 503);
        $second = $this->json($this->dispatchWith($request, $gateway), 200);
        $this->assertSame('creating', $second['payment']['status']);
        $this->assertNull($second['payment']['redirect_url']);
        $this->assertSame(1, $calls);
        $this->assertSame(1, $this->countRows('payment_transactions'));
        $this->assertSame(1, $this->countRows('idempotency_keys'));
    }

    public function testPayExact120SecondBoundary(): void
    {
        [$session, $booking] = $this->fixture();
        $clock = $this->dbNow()->getTimestamp();
        $this->pdo->exec('SET timestamp=' . $clock . '.500000');
        try {
            $this->pdo->prepare('UPDATE bookings SET expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 120 SECOND)-INTERVAL 1 MICROSECOND WHERE public_code=?')->execute([$booking['code']]);
            $this->json($this->dispatch($this->post(['booking_code' => $booking['code'], 'provider' => 'fake'], $session)), 409);
            $this->pdo->prepare('UPDATE bookings SET expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 120 SECOND) WHERE public_code=?')->execute([$booking['code']]);
            $this->json($this->dispatch($this->post(['booking_code' => $booking['code'], 'provider' => 'fake'], $session)), 201);
        } finally {
            $this->pdo->exec('SET timestamp=0');
        }
    }

    public function testVnpayPayOverHttpUsesPeerAddressAndReplaysSameUrl(): void
    {
        [$session, $booking] = $this->fixture();
        $this->config['payment']['enabled_providers'] = ['fake', 'vnpay'];
        $request = fn (): Request => Request::forTest(
            'POST',
            '/api/bookings/pay',
            post: ['booking_code' => $booking['code'], 'provider' => 'vnpay'],
            server: [
                'HTTP_X_CSRF_TOKEN' => $session['csrf'],
                'HTTP_IDEMPOTENCY_KEY' => 'vnpay-http-key',
                'REMOTE_ADDR' => '198.51.100.23',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
            ],
            cookies: ['cinema_session' => $session['secret']]
        );

        $first = $this->json($this->dispatch($request()), 201);
        $second = $this->dispatch($request());
        $replayed = $this->json($second, 200);

        $url = $first['payment']['redirect_url'];
        $this->assertStringStartsWith('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('198.51.100.23', $query['vnp_IpAddr']);
        $this->assertSame('TESTTMN1', $query['vnp_TmnCode']);
        $this->assertSame($url, $replayed['payment']['redirect_url']);
        $this->assertSame('true', $second->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame(1, $this->countRows('payment_transactions'));
        $status = $this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $session));
        $body = $this->json($status, 200);
        $this->assertSame(['code', 'status', 'provider'], array_keys($body['payment']));
        $this->assertSame('vnpay', $body['payment']['provider']);
        foreach (['http-vnpay-secret', 'vnp_', $query['vnp_TxnRef']] as $private) {
            $this->assertStringNotContainsString($private, $status->getBody());
        }
    }

    public function testPayRejectsUntrustedFakeRedirect(): void
    {
        [$session, $booking] = $this->fixture();
        $gateway = $this->gateway(static fn(): CreateResult => new CreateResult('https://evil.example/steal', null, [], 'accepted'));
        $request = $this->post(['booking_code' => $booking['code'], 'provider' => 'fake'], $session);
        $body = $this->json($this->dispatchWith($request, $gateway), 201);
        $this->assertSame('unknown', $body['payment']['status']);
        $this->assertNull($body['payment']['redirect_url']);
    }

    public function testPayRejectsUnimplementedProviderBeforeClaim(): void
    {
        [$session, $booking] = $this->fixture();
        // `vnpay`, `payos` không được bật ở ca này; `momo` được bật nhưng chưa có adapter.
        $this->config['payment']['enabled_providers'] = ['fake', 'momo'];
        $before = $this->databaseState();
        foreach (['vnpay', 'payos', 'momo', ['fake']] as $provider) {
            $body = $this->json($this->dispatch($this->post(['booking_code' => $booking['code'], 'provider' => $provider], $session, 'unimplemented-key')), 422);
            $this->assertSame('invalid_provider', $body['error']);
        }
        $this->assertSame(0, $this->countRows('idempotency_keys'));
        $this->assertSame(0, $this->countRows('payment_transactions'));
        $this->assertSame($before, $this->databaseState());
    }

    public function testInvalidIpnSignatureRunsBeforeAnyMutation(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $fields = $this->fields($row);
        $fields['sig'] = 'invalid';
        $before = $this->databaseState();
        $this->json($this->dispatch($this->ipn($fields)), 400);
        $this->assertSame($before, $this->databaseState());
    }

    public function testOversizedIpnRejectedBeforeMutation(): void
    {
        $before = $this->databaseState();
        $this->json($this->dispatch($this->ipn([], str_repeat('x', 8193))), 413);
        $this->json($this->dispatch($this->ipn([], '{}', 'application/json')), 415);
        $this->json($this->dispatch($this->ipn(['sig' => ['x']])), 400);
        $this->assertSame($before, $this->databaseState());
    }

    public function testIpnDoesNotRequireBrowserSessionOrCsrf(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $response = $this->dispatch($this->ipn($this->fields($row)));
        $this->assertSame(['ok' => true], $this->json($response, 200));
        $this->assertSame('confirmed', $this->bookingByCode($booking['code'])['status']);
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
    }

    public function testFakeLinkSignatureAndAmountAreBoundToAttempt(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $query = ['code' => $row['merchant_ref'], 'amount' => (string) ($row['amount_vnd'] + 1)];
        $query['sig'] = hash_hmac('sha256', $query['code'] . '|' . $query['amount'], 'http-secret');
        $before = $this->databaseState();
        $this->assertHtmlError($this->dispatch($this->get('/payments/fake/pay', $query, $session)), 404);
        $query['sig'] = 'wrong';
        $this->assertHtmlError($this->dispatch($this->get('/payments/fake/pay', $query, $session)), 404);
        $this->assertSame($before, $this->databaseState());
    }

    public function testVnpayRefOnFakeEndpointRejected(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $this->pdo->prepare("UPDATE payment_transactions SET provider='vnpay' WHERE id=?")->execute([$row['id']]);
        $fields = $this->fields($row);
        $event = hash('sha256', $row['merchant_ref'] . '|success|' . $row['amount_vnd'], true);
        $check = $this->pdo->prepare("SELECT COUNT(*) FROM payment_notifications WHERE provider='fake' AND event_key=?");
        $check->execute([$event]);
        $this->assertSame(0, (int) $check->fetchColumn());
        try {
            $this->json($this->dispatch($this->ipn($fields)), 404);
            $this->assertSame('pending_payment', $this->bookingByCode($booking['code'])['status']);
            $this->assertSame('pending', $this->attemptById($row['id'])['status']);
            $q = $this->pdo->prepare("SELECT result_code FROM payment_notifications WHERE provider='fake' AND event_key=? AND transaction_id IS NULL");
            $q->execute([$event]);
            $this->assertSame('transaction_not_found', $q->fetchColumn());
        } finally {
            // Chỉ audit orphan của event ngẫu nhiên do fixture này sở hữu; không dọn residue ngoài test.
            $q = $this->pdo->prepare("DELETE FROM payment_notifications WHERE provider='fake' AND event_key=? AND merchant_ref=? AND transaction_id IS NULL");
            $q->execute([$event, $row['merchant_ref']]);
        }
    }

    #[DataProvider('applyOutcomes')]
    public function testIpnAcknowledgesEveryCommittedApplyOutcome(string $outcome): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $fields = $this->fields($row, in_array($outcome, ['failed', 'ignored'], true) ? 'fail' : 'success');
        if (in_array($outcome, ['replayed', 'unknown_outcome'], true)) {
            $this->applyFields($this->fields($row));
        }
        if ($outcome === 'unknown_outcome' || $outcome === 'amount_mismatch') {
            $fields = (new FakeGateway('http-secret'))->notificationFields($row['merchant_ref'], $row['amount_vnd'] + 1, 'success');
        } elseif ($outcome === 'late_capture') {
            (new BookingService(LaravelConnection::on($this->database->pdo())))->cancelPending(null, $session['id'], $booking['code']);
        } elseif ($outcome === 'duplicate_capture') {
            $this->applyFields($this->fields($row, 'fail'));
            $winner = $this->startRow($session, $booking);
            $this->applyFields($this->fields($winner));
        } elseif ($outcome === 'ignored') {
            $this->pdo->prepare("UPDATE payment_transactions SET status='expired' WHERE id=?")->execute([$row['id']]);
        }
        $ackCalls = 0;
        $gateway = $this->gateway(ack: function (NotificationOutcome $ack) use ($outcome, &$ackCalls): void {
            $ackCalls++;
            $this->assertTrue($ack->accepted);
            $this->assertSame($outcome, $ack->reason);
            $this->assertFalse($this->pdo->inTransaction(), 'ACK chỉ sau commit.');
        });
        $request = $this->ipn($fields);
        $response = $this->dispatchWith($request, $gateway);
        $this->assertSame(['ok' => true], $this->json($response, 200));
        $this->assertSame(1, $ackCalls);
        $this->assertSame(in_array($outcome, ['confirmed', 'replayed', 'unknown_outcome', 'duplicate_capture'], true) ? 1 : 0, $this->countRows('tickets'));
        $this->assertSame($outcome === 'late_capture' || $outcome === 'duplicate_capture' || $outcome === 'amount_mismatch' ? 1 : 0, $this->countRows('refunds'));
    }

    public static function applyOutcomes(): array
    {
        return array_map(static fn(string $outcome): array => [$outcome], ['confirmed', 'failed', 'replayed', 'late_capture', 'duplicate_capture', 'amount_mismatch', 'unknown_outcome', 'ignored']);
    }

    public function testIpnCommitFailureNeverAcknowledgesAccepted(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $fault = $this->faultConnection();
        $injected = false;
        // Chỉ lỗi đúng commit của capture: attempt đã `succeeded` bên trong transaction đó.
        $fault->failNextCommit('rollback_then_throw', static function (PDO $pdo) use ($row, &$injected): bool {
            $query = $pdo->prepare('SELECT status FROM payment_transactions WHERE id=?');
            $query->execute([$row['id']]);

            return $injected = $query->fetchColumn() === 'succeeded';
        });
        $request = $this->ipn($this->fields($row));
        $calls = 0;
        $gateway = $this->gateway(ack: static function () use (&$calls): void {
            $calls++;
        });
        $this->json($this->dispatchWith($request, $gateway, $fault), 503);
        $this->assertTrue($injected, 'Lỗi phải được tiêm đúng commit capture.');
        $this->assertSame(0, $calls);
        $this->assertSame('pending', $this->attemptById($row['id'])['status']);
        $this->assertSame(0, $this->countRows('tickets'));
    }

    public function testLostCommitAckRetryReplaysExactlyOnce(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $fault = $this->faultConnection();
        $fault->failNextCommit('commit_then_throw');
        $request = $this->ipn($this->fields($row));
        $this->json($this->dispatchWith($request, $this->gateway(), $fault), 503);
        $this->assertSame(1, $this->countRows('tickets'));
        $this->json($this->dispatch($request), 200);
        $this->assertSame(1, $this->countRows('tickets'));
        $this->assertSame(1, $this->countRows('jobs'));
    }

    public function testIpnExhausted1213And1205Return503(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        foreach ([1213, 1205] as $code) {
            $fault = $this->faultConnection();
            $fault->failExecute('/from `showtimes`.*for update/s', 2, $code, $code === 1213);
            $request = $this->ipn($this->fields($row));
            $response = $this->dispatchWith($request, $this->gateway(), $fault);
            $this->json($response, 503);
            $this->assertSame('1', $response->getHeaders()['Retry-After'] ?? null);
            $this->assertSame(2, $fault->executeCount('/from `showtimes`.*for update/s'));
            $this->assertFalse($fault->inTransaction());
        }
        $this->assertSame(0, $this->countRows('tickets'));
    }

    public function testIpnOtherExceptionsDoNotBecomeSuccessfulAck(): void
    {
        $request = $this->ipn([]);
        $gateway = $this->gateway(verify: static function (): VerifiedNotification {
            throw new \RuntimeException('sensitive raw notification');
        });
        $before = $this->databaseState();
        $this->assertFalse($this->json($this->dispatchWith($request, $gateway), 503)['ok']);
        $this->assertSame($before, $this->databaseState());
    }

    public function testIpnMissingEncryptionKeyDoesNotMutate(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $this->config['app_keys'] = '';
        $before = $this->databaseState();
        $this->json($this->dispatch($this->ipn($this->fields($row))), 503);
        $this->assertSame($before, $this->databaseState());
    }

    public function testIpnRollbackFailureDoesNotRetryOnPoisonedConnection(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        $fault = $this->faultConnection();
        $fault->failExecute('/from `showtimes`.*for update/s', 1, 1205);
        $fault->failNextRollback();
        $request = $this->ipn($this->fields($row));
        $this->json($this->dispatchWith($request, $this->gateway(), $fault), 503);
        $this->assertSame(1, $fault->executeCount('/from `showtimes`.*for update/s'));
        $this->assertSame(1, $fault->rollbackCallCount());
        $this->assertSame(0, $this->countRows('tickets'));
    }

    private function faultConnection(): FaultInjectingPdo
    {
        return new FaultInjectingPdo(sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT')), getenv('CINEMA_DB_USER'), getenv('CINEMA_DB_PASSWORD'));
    }

    private function startRow(array $session, array $booking): array
    {
        $attempt = $this->start($session, $booking);
        $q = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE public_code=?');
        $q->execute([$attempt['paymentCode']]);
        return $q->fetch();
    }

    private function attemptById(int $id): array
    {
        $q = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE id=?');
        $q->execute([$id]);
        return $q->fetch();
    }

    private function fields(array $row, string $result = 'success'): array
    {
        return (new FakeGateway('http-secret'))->notificationFields($row['merchant_ref'], $row['amount_vnd'], $result);
    }

    private function ipn(array $fields, ?string $raw = null, string $contentType = 'application/x-www-form-urlencoded'): Request
    {
        return Request::forTest('POST', '/api/payments/fake/ipn', post: $fields, server: ['CONTENT_TYPE' => $contentType])
            ->withAttribute('__contentType', $contentType)->withAttribute('__rawBody', $raw ?? http_build_query($fields));
    }

    private function applyFields(array $fields): void
    {
        $gateway = $this->registry()->forProvider('fake');
        (new PaymentService(LaravelConnection::on($this->pdo), $this->registry(), TokenVault::fromKeySpec($this->config['app_keys'])))->applyVerified('fake', $gateway->verifyNotification([], $fields, ''), '', 'ipn');
    }

    public function testPayMissingEncryptionKeyDoesNotClaimOrMutate(): void
    {
        [$session, $booking] = $this->fixture();
        $this->config['app_keys'] = '';
        $this->json($this->dispatch($this->post(['booking_code' => $booking['code'], 'provider' => 'fake'], $session, 'missing-key')), 503);
        $this->assertSame(0, $this->countRows('idempotency_keys'));
        $this->assertSame(0, $this->countRows('payment_transactions'));
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    private function post(array $post, ?array $session = null, ?string $key = null): Request
    {
        return Request::forTest('POST', '/api/bookings/pay', post: $post, server: array_filter([
            'HTTP_X_CSRF_TOKEN' => $session['csrf'] ?? null, 'HTTP_IDEMPOTENCY_KEY' => $key,
        ]), cookies: $session ? ['cinema_session' => $session['secret']] : []);
    }

    /** Request qua route thật với cổng `fake` thay bằng test double (và PDO tiêm lỗi nếu có). */
    private function dispatchWith(Request $request, PaymentGateway $gateway, ?PDO $pdo = null): Response
    {
        $this->gatewayOverride = $gateway;
        try {
            return $this->withLegacyEnv($this->legacyEnv(), fn (): Response => $this->dispatchLegacy($request, $pdo ?? $this->pdo));
        } finally {
            $this->gatewayOverride = null;
        }
    }

    private function bootLegacyApp(?PDO $pdo): Application
    {
        $app = $this->bootBaseLegacyApp($pdo);
        if ($pdo !== null) {
            // Service bỏ connection sau deadlock hay lỗi commit: lần dùng sau vẫn là PDO tiêm lỗi.
            $app['db']->connection('mysql')->setReconnector(static function ($connection) use ($pdo): void {
                $connection->setPdo($pdo)->setReadPdo($pdo);
            });
        }
        if ($this->gatewayOverride !== null) {
            $gateway = $this->gatewayOverride;
            $app->bind(PaymentGatewayRegistry::class, fn (): PaymentGatewayRegistry => $this->registry(['fake' => $gateway]));
        }

        return $app;
    }

    private function gateway(?\Closure $create = null, ?\Closure $verify = null, ?\Closure $ack = null): PaymentGateway
    {
        return new class ($create, $verify, $ack) implements PaymentGateway {
            private FakeGateway $fake;
            public function __construct(
                private readonly ?\Closure $create,
                private readonly ?\Closure $verify,
                private readonly ?\Closure $ack
            ) {
                $this->fake = new FakeGateway('http-secret');
            }

            public function provider(): string
            {
                return 'fake';
            }

            public function merchantAccountCode(): string
            {
                return 'FAKE';
            }

            public function protocolVersion(): string
            {
                return 'fake-v1';
            }

            public function createPayment(PaymentRequest $request): CreateResult
            {
                return $this->create ? ($this->create)($request) : $this->fake->createPayment($request);
            }

            public function verifyNotification(array $query, array $body, string $raw): VerifiedNotification
            {
                return $this->verify ? ($this->verify)($query, $body, $raw) : $this->fake->verifyNotification($query, $body, $raw);
            }

            public function query(PaymentQuery $query): QueryResult
            {
                throw new \LogicException('HTTP không được query gateway.');
            }

            public function acknowledge(NotificationOutcome $outcome): GatewayAckResponse
            {
                if ($this->ack) {
                    ($this->ack)($outcome);
                }
                return $this->fake->acknowledge($outcome);
            }
        };
    }

    private function fixture(): array
    {
        $fx = $this->makeFixture();
        $session = $this->session();
        $hold = $this->holdFor($session['id'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->database->pdo())))->createFromHold($session['id'], null, $hold, ['name' => 'Khách HTTP', 'email' => 'http@example.com']);
        return [$session, $booking];
    }

    private function start(array $session, array $booking): array
    {
        return (new PaymentService(LaravelConnection::on($this->pdo), $this->registry(), TokenVault::fromKeySpec($this->config['app_keys'])))->startAttempt($booking['code'], 'fake', null, $session['id']);
    }

    private function registry(array $overrides = []): PaymentGatewayRegistry
    {
        return PaymentGatewayRegistry::fromConfig($this->config['payment'], $this->config['app_env'], $overrides);
    }

    /** Phiên khách có visitor và token CSRF (thay createSession(null) cũ). */
    private function session(): array
    {
        $login = $this->guestCookie($this->pdo);
        $this->trackSessionId($login['visitorId']);

        return ['id' => $login['visitorId'], 'secret' => $login['cookie'], 'csrf' => $login['token']];
    }

    /** Bridge đọc config/cinema/*.php từ env: chuyển cấu hình của ca sang env. */
    private function legacyEnv(): array
    {
        return [
            'CINEMA_APP_ENV' => (string) $this->config['app_env'],
            'CINEMA_APP_KEYS' => (string) $this->config['app_keys'],
            'CINEMA_PAYMENT_PROVIDERS' => implode(',', $this->config['payment']['enabled_providers']),
            'CINEMA_PAYMENT_FAKE_SECRET' => (string) ($this->config['payment']['fake']['secret'] ?? ''),
            'CINEMA_VNPAY_TMN_CODE' => 'TESTTMN1',
            'CINEMA_VNPAY_HASH_SECRET' => 'http-vnpay-secret',
            'CINEMA_PAYOS_CLIENT_ID' => (string) ($this->config['payment']['payos']['client_id'] ?? ''),
            'CINEMA_PAYOS_API_KEY' => (string) ($this->config['payment']['payos']['api_key'] ?? ''),
            'CINEMA_PAYOS_CHECKSUM_KEY' => (string) ($this->config['payment']['payos']['checksum_key'] ?? ''),
        ];
    }

    private function dispatch(Request $request): Response
    {
        return $this->withLegacyEnv($this->legacyEnv(), fn (): Response => $this->dispatchLegacy($request, $this->pdo));
    }

    private function get(string $path, array $query = [], ?array $session = null): Request
    {
        return Request::forTest('GET', $path, query: $query, cookies: $session ? ['cinema_session' => $session['secret']] : []);
    }

    private function json(Response $response, int $status): array
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertStringStartsWith('application/json', $response->getHeaders()['Content-Type'] ?? '');
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertHtmlError(Response $response, int $status): void
    {
        $this->assertSame($status, $response->getStatus());
        $this->assertStringStartsWith('text/html', $response->getHeaders()['Content-Type'] ?? '');
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }
}
