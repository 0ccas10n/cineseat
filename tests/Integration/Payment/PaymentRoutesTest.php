<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Controllers\PaymentController;
use App\Core\View;
use App\Services\IdempotencyService;
use App\Services\Payment\PaymentReadService;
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
use PHPUnit\Framework\Attributes\DataProvider;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use PHPUnit\Framework\TestCase;

/** Biên Router thật: session, CSRF, snapshot chỉ đọc và ACK sau commit. */
final class PaymentRoutesTest extends TestCase
{
    use BookingFixtureTrait;

    private Database $database;
    private array $config;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->database = new Database(null, $this->pdo);
        $this->config = require dirname(__DIR__, 3) . '/config/app.php';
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
        $context = new AppContext($this->config, $this->database);
        $user = $this->makeCustomer();
        $rotated = $context->sessionManager->rotateSession($session['id'], hash('sha256', $session['secret']), $user['userId'], '{}', Request::forTest('POST', '/login'));
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $session)), 401);
        $session['secret'] = $rotated['secret'];
        $this->json($this->dispatch($this->get('/api/bookings/payment-status', ['code' => $booking['code']], $session)), 200);
    }

    public function testReturnCannotConfirmFromBrowserSuccessFlag(): void
    {
        $beforeUnsupported = $this->databaseState();
        foreach (['vnpay', 'payos', 'momo'] as $provider) {
            $this->json($this->dispatch($this->get('/payments/return', ['provider' => $provider, 'code' => str_repeat('a', 48)])), 404);
        }
        $this->assertSame($beforeUnsupported, $this->databaseState());
        [$session, $booking] = $this->fixture();
        $before = $this->databaseState();
        $response = $this->dispatch($this->get('/payments/return', ['provider' => 'fake', 'code' => $booking['code'], 'success' => 'true', 'amount' => '1'], $session));
        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('pending_payment', $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame($before, $this->databaseState());
        $this->assertSame(404, $this->dispatch($this->get('/payments/return', ['provider' => 'vnpay', 'code' => $booking['code']], $session))->getStatus());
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
        $router = $this->router(new AppContext($this->config, $this->database));
        $this->assertArrayNotHasKey('/payments/fake/pay', $router->getRoutes());
        $this->assertArrayNotHasKey('/api/payments/fake/ipn', $router->getRoutes());
        $router->dispatch(Request::forTest('GET', '/payments/fake/pay'));
        $this->assertSame(404, http_response_code());
        $router->dispatch(Request::forTest('POST', '/api/payments/fake/ipn'));
        $this->assertSame(404, http_response_code());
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
        $idempotency = new IdempotencyService($this->database);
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
        $this->json($this->controller($request, $gateway, new Database(null, $fault))->pay($request), 503);
        $second = $this->json($this->controller($request, $gateway)->pay($request), 200);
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

    public function testPayRejectsUntrustedFakeRedirect(): void
    {
        [$session, $booking] = $this->fixture();
        $gateway = $this->gateway(static fn(): CreateResult => new CreateResult('https://evil.example/steal', null, [], 'accepted'));
        $request = $this->post(['booking_code' => $booking['code'], 'provider' => 'fake'], $session);
        $body = $this->json($this->controller($request, $gateway)->pay($request), 201);
        $this->assertSame('unknown', $body['payment']['status']);
        $this->assertNull($body['payment']['redirect_url']);
    }

    public function testPayRejectsUnimplementedProviderBeforeClaim(): void
    {
        [$session, $booking] = $this->fixture();
        $this->config['payment']['enabled_providers'] = ['fake', 'vnpay', 'payos', 'momo'];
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
        $this->json($this->dispatch($this->get('/payments/fake/pay', $query, $session)), 404);
        $query['sig'] = 'wrong';
        $this->json($this->dispatch($this->get('/payments/fake/pay', $query, $session)), 400);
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
            (new BookingService($this->database))->cancelPending(null, $session['id'], $booking['code']);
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
        $response = $this->controller($request, $gateway)->fakeIpn($request);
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
        $fault->failNextCommit('rollback_then_throw');
        $request = $this->ipn($this->fields($row));
        $calls = 0;
        $gateway = $this->gateway(ack: static function () use (&$calls): void {
            $calls++;
        });
        $this->json($this->controller($request, $gateway, new Database(null, $fault))->fakeIpn($request), 503);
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
        $this->json($this->controller($request, $this->gateway(), new Database(null, $fault))->fakeIpn($request), 503);
        $this->assertSame(1, $this->countRows('tickets'));
        $this->json($this->dispatch($request), 200);
        $this->assertSame(1, $this->countRows('tickets'));
        $this->assertSame(1, $this->countRows('outbox_messages'));
    }

    public function testIpnExhausted1213And1205Return503(): void
    {
        [$session, $booking] = $this->fixture();
        $row = $this->startRow($session, $booking);
        foreach ([1213, 1205] as $code) {
            $fault = $this->faultConnection();
            $fault->failExecute('/FROM showtimes.*FOR UPDATE/s', 2, $code, $code === 1213);
            $request = $this->ipn($this->fields($row));
            $response = $this->controller($request, $this->gateway(), new Database(null, $fault))->fakeIpn($request);
            $this->json($response, 503);
            $this->assertSame('1', $response->getHeaders()['Retry-After'] ?? null);
            $this->assertSame(2, $fault->executeCount('/FROM showtimes.*FOR UPDATE/s'));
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
        $this->assertFalse($this->json($this->controller($request, $gateway)->fakeIpn($request), 503)['ok']);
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
        $fault->failExecute('/FROM showtimes.*FOR UPDATE/s', 1, 1205);
        $fault->failNextRollback();
        $request = $this->ipn($this->fields($row));
        $this->json($this->controller($request, $this->gateway(), new Database(null, $fault))->fakeIpn($request), 503);
        $this->assertSame(1, $fault->executeCount('/FROM showtimes.*FOR UPDATE/s'));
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
        (new PaymentService($this->database, $this->registry(), TokenVault::fromKeySpec($this->config['app_keys'])))->applyVerified('fake', $gateway->verifyNotification([], $fields, ''), '', 'ipn');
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

    private function controller(Request $request, PaymentGateway $gateway, ?Database $database = null): PaymentController
    {
        $database ??= $this->database;
        $context = new AppContext($this->config, $database);
        $context->loadSession($request);
        $registry = $this->registry(['fake' => $gateway]);
        return new PaymentController($context, new PaymentReadService($database, $registry), new IdempotencyService($database), $registry, new View(),
            fn(): PaymentService => new PaymentService($database, $registry, TokenVault::fromKeySpec($this->config['app_keys'])));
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
        $context = new AppContext($this->config, $this->database);
        $session = $context->sessionManager->createSession(null, Request::forTest('GET', '/login'));
        $this->trackSessionId($session['id']);
        $session['csrf'] = $context->csrf->getOrCreateToken($session['id']);
        $hold = $this->holdFor($session['id'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = (new BookingService($this->database))->createFromHold($session['id'], null, $hold, ['name' => 'Khách HTTP', 'email' => 'http@example.com']);
        return [$session, $booking];
    }

    private function start(array $session, array $booking): array
    {
        return (new PaymentService($this->database, $this->registry(), TokenVault::fromKeySpec($this->config['app_keys'])))->startAttempt($booking['code'], 'fake', null, $session['id']);
    }

    private function registry(array $overrides = []): PaymentGatewayRegistry
    {
        return PaymentGatewayRegistry::fromConfig($this->config['payment'], $this->config['app_env'], $overrides);
    }

    private function router(AppContext $context): Router
    {
        $router = new Router();
        (require dirname(__DIR__, 3) . '/routes/web.php')($router, $context);
        return $router;
    }

    private function dispatch(Request $request): Response
    {
        $context = new AppContext($this->config, $this->database);
        return $context->attachSessionCookie($this->router($context)->dispatch($request));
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
}
