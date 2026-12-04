<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Services\IdempotencyService;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\DispatchesHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm biên HTTP thật để session/CSRF, quyền sở hữu và giá không bị bỏ qua ở controller.
 *
 * @group integration
 */
final class BookingApiTest extends TestCase
{
    use BookingFixtureTrait;
    use DispatchesHttp;

    private const JSON = 'application/json; charset=utf-8';
    private const RFC3339 = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/';

    /** @var array<string,mixed> */
    private array $appConfig;
    private ?FaultInjectingPdo $faultPdo = null;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        if ($this->faultPdo?->inTransaction()) {
            $this->cleanupBlocked = 'fault PDO còn transaction mở';
        }
        $this->faultPdo = null;
        $this->tearDownHoldFixture('BookingApiTest');
    }

    public function testCreateRequiresSessionAndCsrf(): void
    {
        $fx = $this->makeFixture();
        $before = $this->databaseState();
        $this->assertError($this->dispatch(Request::forTest('POST', '/api/bookings', post: [
            'hold_code' => str_repeat('0', 48),
        ])), 401, 'no_session');
        $this->assertSame($before, $this->databaseState());

        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        foreach ([null, str_repeat('0', 32)] as $invalidToken) {
            $before = $this->httpDatabaseState($sessionId);
            $this->assertError($this->dispatch($this->post(
                '/api/bookings', ['hold_code' => $hold['code']], $secret, $invalidToken
            )), 403, 'invalid_csrf');
            $this->assertSame($before, $this->httpDatabaseState($sessionId));
        }
    }

    public function testGuestCreateWithContactSucceeds(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $this->trackSessionBySecret($secret);
        $hold = $this->createHold($fx, $secret, $token);

        $body = $this->json($this->dispatch($this->post('/api/bookings', [
            'hold_code' => $hold['code'],
            'contact' => ['name' => 'Khách vãng lai', 'email' => 'guest-http@example.com'],
        ], $secret, $token)), 201);
        $this->assertTrue($body['ok']);

        $current = $this->json($this->dispatch($this->get('/api/bookings/current', ['code' => $body['booking']['code']], $secret)), 200);
        $this->assertSame($body['booking']['code'], $current['booking']['code']);

        [$otherSecret] = $this->startGuest($fx['showtimeId']);
        $this->trackSessionBySecret($otherSecret);
        $this->assertError(
            $this->dispatch($this->get('/api/bookings/current', ['code' => $body['booking']['code']], $otherSecret)),
            404,
            'booking_not_found'
        );
    }

    public function testGuestCreateWithoutContactIs422(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $sessionId = $this->trackSessionBySecret($secret);
        $hold = $this->createHold($fx, $secret, $token);
        $before = $this->httpDatabaseState($sessionId);

        $body = $this->assertError(
            $this->dispatch($this->post('/api/bookings', ['hold_code' => $hold['code']], $secret, $token)),
            422,
            'invalid_booking'
        );

        $this->assertSame('name', $body['field']);
        $this->assertSame($before, $this->httpDatabaseState($sessionId));
    }

    /** QA-02: SĐT liên hệ sai định dạng bị trả 422 trên ô `phone`, không tạo đơn. */
    public function testGuestCreateWithMalformedPhoneIs422(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $sessionId = $this->trackSessionBySecret($secret);
        $hold = $this->createHold($fx, $secret, $token);
        $before = $this->httpDatabaseState($sessionId);

        $body = $this->assertError($this->dispatch($this->post('/api/bookings', [
            'hold_code' => $hold['code'],
            'contact' => ['name' => 'Khách vãng lai', 'email' => 'guest-phone@example.com', 'phone' => 'abc'],
        ], $secret, $token)), 422, 'invalid_booking');

        $this->assertSame('phone', $body['field']);
        $this->assertSame($before, $this->httpDatabaseState($sessionId));
    }

    public function testCreateWithComboOverHttp(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $concessionId = $this->seedConcession(['price_vnd' => 25000]);

        $body = $this->json($this->dispatch($this->post('/api/bookings', [
            'hold_code' => $hold['code'],
            'concessions' => [['concession_id' => (string) $concessionId, 'quantity' => '2']],
        ], $secret, $token)), 201);

        $this->assertCount(1, $body['booking']['concessions']);
        $this->assertSame(50000, $body['booking']['concessions'][0]['line_total_vnd']);
        $this->assertSame($body['booking']['subtotal_vnd'], $body['booking']['total_vnd']);
    }

    public function testCreateRejectsInactiveComboOverHttp(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $inactive = $this->seedConcession(['is_active' => 0]);
        $before = $this->httpDatabaseState($sessionId);

        $body = $this->assertError($this->dispatch($this->post('/api/bookings', [
            'hold_code' => $hold['code'],
            'concessions' => [['concession_id' => (string) $inactive, 'quantity' => '1']],
        ], $secret, $token)), 422, 'invalid_booking');

        $this->assertSame('concession_id', $body['field']);
        $this->assertSame($before, $this->httpDatabaseState($sessionId));
    }

    public function testCreateWithIdempotencyKeyReplaysSameBooking(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $concessionA = $this->seedConcession(['price_vnd' => 20000]);
        $concessionB = $this->seedConcession(['price_vnd' => 30000]);
        $key = 'idem-' . bin2hex(random_bytes(8));
        $post = [
            'hold_code' => $hold['code'],
            'concessions' => [
                ['concession_id' => (string) $concessionA, 'quantity' => '1'],
                ['concession_id' => (string) $concessionB, 'quantity' => '2'],
            ],
        ];

        $first = $this->json($this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key)), 201);
        $this->assertCount(2, $first['booking']['concessions']);
        $this->assertSame(1, $this->bookingCountForShowtime($fx['showtimeId']));

        $replayResponse = $this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key));
        $second = $this->json($replayResponse, 200);

        $this->assertSame('true', $replayResponse->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame($first['booking']['code'], $second['booking']['code']);
        $this->assertSame($first['booking']['concessions'], $second['booking']['concessions']);
        // Vẫn đúng 1 booking/booking_concessions — replay không tạo đơn hay trừ ghế/đồ ăn lần hai.
        $this->assertSame(1, $this->bookingCountForShowtime($fx['showtimeId']));

        // Đảo thứ tự dòng combo cùng key ⇒ cùng hash (D8-style canonical sort) ⇒ vẫn replay, không 409.
        $reordered = $post;
        $reordered['concessions'] = array_reverse($post['concessions']);
        $reorderedResponse = $this->dispatch($this->postWithIdempotencyKey($reordered, $secret, $token, $key));
        $this->assertSame('true', $reorderedResponse->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->json($reorderedResponse, 200);

        $conflict = $this->postWithIdempotencyKey(['hold_code' => str_repeat('1', 48)], $secret, $token, $key);
        $this->assertError($this->dispatch($conflict), 409, 'idempotency_key_reused');
    }

    /** Replay theo key đọc trạng thái hiện tại (kể cả hết hạn chưa quét), giữ snapshot ghế/combo và không ghi. */
    public function testReplayAfterExpiryAndCatalogChangeKeepsSnapshot(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $concession = $this->seedConcession(['price_vnd' => 20000]);
        $key = 'idem-' . bin2hex(random_bytes(8));
        $post = [
            'hold_code' => $hold['code'],
            'concessions' => [['concession_id' => (string) $concession, 'quantity' => '2']],
        ];
        $first = $this->json($this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key)), 201);

        $this->pdo->prepare("UPDATE concessions SET name = 'Combo đã đổi', price_vnd = 99000 WHERE id = ?")
            ->execute([$concession]);
        $this->forceBookingExpired($first['booking']['code']);
        $sessionId = (int) $this->visitorIdFromCookie($secret);
        $before = $this->httpDatabaseState($sessionId);

        $response = $this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key));
        $replayed = $this->json($response, 200);

        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame('created', $replayed['outcome']);
        $this->assertSame('expired', $replayed['booking']['status']);
        $this->assertSame($first['booking']['items'], $replayed['booking']['items']);
        $this->assertSame($first['booking']['concessions'], $replayed['booking']['concessions']);
        $this->assertSame($first['booking']['total_vnd'], $replayed['booking']['total_vnd']);
        $this->assertSame($before, $this->httpDatabaseState($sessionId), 'Replay không ghi gì.');
    }

    /** B7: hủy qua HTTP rồi gửi lại key ban đầu ⇒ trạng thái hiện tại, snapshot cũ, không ghi gì. */
    public function testReplayAfterHttpCancelReturnsCancelledSnapshot(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $concession = $this->seedConcession(['price_vnd' => 20000]);
        $key = 'idem-' . bin2hex(random_bytes(8));
        $post = [
            'hold_code' => $hold['code'],
            'concessions' => [['concession_id' => (string) $concession, 'quantity' => '1']],
        ];
        $first = $this->json($this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key)), 201);
        $this->json($this->dispatch($this->post('/api/bookings/cancel', ['code' => $first['booking']['code']], $secret, $token)), 200);
        $this->pdo->prepare("UPDATE concessions SET name = 'Combo đã đổi', price_vnd = 99000 WHERE id = ?")
            ->execute([$concession]);
        $sessionId = (int) $this->visitorIdFromCookie($secret);
        $before = $this->httpDatabaseState($sessionId);

        $response = $this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key));
        $replayed = $this->json($response, 200);

        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame('cancelled', $replayed['booking']['status']);
        $this->assertSame($first['booking']['code'], $replayed['booking']['code']);
        $this->assertSame($first['booking']['items'], $replayed['booking']['items']);
        $this->assertSame($first['booking']['concessions'], $replayed['booking']['concessions']);
        $this->assertSame($before, $this->httpDatabaseState($sessionId), 'Replay không ghi gì.');
    }

    /** B8: mất ACK commit của business tx ⇒ 503, key vẫn completed; gửi lại là replay, chỉ có một đơn. */
    public function testLostCommitAckThenRetryReplaysSingleBooking(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $key = 'idem-' . bin2hex(random_bytes(8));
        $post = ['hold_code' => $hold['code']];
        $fault = $this->faultPdo = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $fault->query('SELECT DATABASE()')->fetchColumn());
        $hex = bin2hex(hash('sha256', $key, true));
        $fired = false;
        // Chỉ trúng commit của business tx: lúc đó (trong tx) hàng key đã `completed`.
        $fault->failNextCommit('commit_then_throw', static function (PDO $pdo) use ($hex, &$fired): bool {
            $completed = (int) $pdo->query(
                "SELECT COUNT(*) FROM idempotency_keys WHERE key_hash = UNHEX('{$hex}') AND status = 'completed'"
            )->fetchColumn() === 1;
            $fired = $fired || $completed;
            return $completed;
        });

        $log = (string) tempnam(sys_get_temp_dir(), 'booking-ack-');
        $previous = ini_set('error_log', $log);
        try {
            $lost = $this->dispatchLegacy($this->postWithIdempotencyKey($post, $secret, $token, $key), $fault);
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertTrue($fired, 'Lỗi commit phải thật sự được tiêm.');
        $this->assertError($lost, 503, 'commit_outcome_unknown');
        $this->assertFalse($fault->inTransaction());
        $this->assertStringContainsString('[bookings.', $logged);
        $this->assertStringNotContainsString('idempotency fail()', $logged, 'Không được gọi fail().');
        $stored = $this->pdo->prepare('SELECT status FROM idempotency_keys WHERE actor_scope_hash = ? AND route = ? AND key_hash = ?');
        $stored->execute([
            hash('sha256', IdempotencyService::sessionScope($sessionId), true),
            'POST /api/bookings',
            hash('sha256', $key, true),
        ]);
        $this->assertSame('completed', $stored->fetchColumn(), 'Không được gọi fail() khi commit không xác định.');
        $this->assertSame(1, $this->bookingCountForShowtime($fx['showtimeId']));

        $response = $this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key));
        $retry = $this->json($response, 200);

        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame('pending_payment', $retry['booking']['status']);
        $this->assertSame(1, $this->bookingCountForShowtime($fx['showtimeId']));
    }

    /** Roadmap P7: gửi lại cùng key trả đúng ảnh chụp đơn của lần đầu. */
    public function test_idempotent_replay_same_snapshot(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $key = 'idem-' . bin2hex(random_bytes(8));
        $post = [
            'hold_code' => $hold['code'],
            'concessions' => [['concession_id' => (string) $this->seedConcession(), 'quantity' => '2']],
        ];

        $first = $this->json($this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key)), 201);
        $response = $this->dispatch($this->postWithIdempotencyKey($post, $secret, $token, $key));
        $replay = $this->json($response, 200);

        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame($first['booking'], $replay['booking']);
        $this->assertSame(1, $this->bookingCountForShowtime($fx['showtimeId']));
    }

    /** Lỗi ghi đơn mang email khách trong binding: 503 và log không chứa email. */
    public function testInsertFailureDoesNotLogContact(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $this->trackSessionBySecret($secret);
        $hold = $this->createHold($fx, $secret, $token);
        $email = 'binding-' . bin2hex(random_bytes(6)) . '@example.com';
        $fault = $this->faultPdo = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $fault->query('SELECT DATABASE()')->fetchColumn());
        $insert = '/\Ainsert into `bookings`/';
        $fault->failExecute($insert, 1, 1205);
        $log = (string) tempnam(sys_get_temp_dir(), 'booking-log-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->dispatchLegacy($this->post('/api/bookings', [
                'hold_code' => $hold['code'], 'contact' => ['name' => 'Khách log', 'email' => $email],
            ], $secret, $token), $fault);
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertError($response, 503, 'service_unavailable');
        $this->assertSame(1, $fault->executeCount($insert), 'Lỗi phải được tiêm đúng một lần.');
        $this->assertContains($email, $fault->injectedBindings());
        $this->assertStringContainsString('[bookings.', $logged);
        $this->assertStringNotContainsString($email, $logged);
        $this->assertSame(0, $this->bookingCountForShowtime($fx['showtimeId']));
    }

    /** Commit đơn hỏng khi transaction còn mở ⇒ PDO đó chỉ được rollback, phiên ghi ở kết nối mới. */
    public function testBusinessCommitFailureStillSavesSession(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $laravelSession = (string) $this->sessionIdFromCookie($secret);
        $this->pdo->prepare('UPDATE sessions SET last_activity = last_activity - 100 WHERE id = ?')->execute([$laravelSession]);
        $activity = function () use ($laravelSession): int {
            $statement = $this->pdo->prepare('SELECT last_activity FROM sessions WHERE id = ?');
            $statement->execute([$laravelSession]);
            return (int) $statement->fetchColumn();
        };
        $before = $activity();
        $this->assertGreaterThan(0, $before);
        $showtimeId = $fx['showtimeId'];
        $fault = $this->faultPdo = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $fault->query('SELECT DATABASE()')->fetchColumn());
        $fired = false;
        $fault->failNextCommit('throw_keep_open', static function (PDO $pdo) use ($showtimeId, &$fired): bool {
            $booking = (int) $pdo->query("SELECT COUNT(*) FROM bookings WHERE showtime_id = {$showtimeId}")->fetchColumn() === 1;
            $fired = $fired || $booking;
            return $booking;
        });

        $response = $this->dispatchLegacy($this->post('/api/bookings', ['hold_code' => $hold['code']], $secret, $token), $fault);

        $this->assertTrue($fired, 'Lỗi commit phải thật sự được tiêm.');
        $this->assertError($response, 503, 'commit_outcome_unknown');
        $this->assertFalse($fault->inTransaction());
        $events = $fault->events();
        $commits = array_keys($events, 'COMMIT', true);
        $this->assertNotEmpty($commits);
        $this->assertSame(['ROLLBACK'], array_slice($events, end($commits) + 1));
        $this->assertGreaterThan($before, $activity(), 'Phiên phải được ghi trên kết nối mới.');
        $this->assertSame(0, $this->bookingCountForShowtime($showtimeId));
    }

    public function testInvalidIdempotencyKeyFormatIs422(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $request = $this->postWithIdempotencyKey(['hold_code' => $hold['code']], $secret, $token, 'short');

        $this->assertError($this->dispatch($request), 422, 'invalid_idempotency_key');
    }

    public function testGuestCurrentAndCancelNoLongerRequireLogin(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $this->trackSessionBySecret($secret);

        // Guest hợp lệ (có session) nhưng mã không tồn tại ⇒ lỗi nghiệp vụ 404, không còn 401.
        $this->assertError(
            $this->dispatch($this->get('/api/bookings/current', ['code' => str_repeat('0', 48)], $secret)),
            404,
            'booking_not_found'
        );
        $this->assertError(
            $this->dispatch($this->post('/api/bookings/cancel', ['code' => str_repeat('0', 48)], $secret, $token)),
            404,
            'booking_not_found'
        );
    }

    public function testCancelAndCurrentAllowGuestWithoutLogin(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $this->trackSessionBySecret($secret);
        $hold = $this->createHold($fx, $secret, $token);
        $created = $this->json($this->dispatch($this->post('/api/bookings', [
            'hold_code' => $hold['code'],
            'contact' => ['name' => 'Khách vãng lai', 'email' => 'guest-cancel-http@example.com'],
        ], $secret, $token)), 201);

        $current = $this->json($this->dispatch($this->get('/api/bookings/current', ['code' => $created['booking']['code']], $secret)), 200);
        $this->assertSame($created['booking']['code'], $current['booking']['code']);

        $cancelled = $this->json($this->dispatch($this->post('/api/bookings/cancel', ['code' => $created['booking']['code']], $secret, $token)), 200);
        $this->assertSame('cancelled', $cancelled['booking']['status']);
    }

    public function testNoSessionAtAllIs401(): void
    {
        $this->assertError($this->dispatch(Request::forTest('GET', '/api/bookings/current', query: [
            'code' => str_repeat('0', 48),
        ])), 401, 'no_session');
    }

    public function testCreateThenReplayOverHttp(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $this->pdo->prepare('UPDATE showtime_seats SET price_vnd = 120000 WHERE showtime_id = ? AND seat_id = ?')
            ->execute([$fx['showtimeId'], $fx['seats'][1]]);
        $hold = $this->createHold($fx, $secret, $token);
        $request = $this->post('/api/bookings', ['hold_code' => $hold['code']], $secret, $token);

        $created = $this->json($this->dispatch($request), 201);

        $this->assertSame(['ok', 'outcome', 'booking', 'server_now'], array_keys($created));
        $this->assertTrue($created['ok']);
        $this->assertSame('created', $created['outcome']);
        $this->assertBookingPayload($created['booking'], 195000);
        $this->assertMatchesRegularExpression(self::RFC3339, $created['server_now']);
        $this->assertNoInternalIds($created);
        $before = $this->httpDatabaseState($sessionId);

        $replayed = $this->json($this->dispatch($request), 200);

        $this->assertSame(['ok', 'outcome', 'booking', 'server_now'], array_keys($replayed));
        $this->assertTrue($replayed['ok']);
        $this->assertSame('existing', $replayed['outcome']);
        $this->assertSame($created['booking'], $replayed['booking']);
        $this->assertBookingPayload($replayed['booking'], 195000);
        $this->assertMatchesRegularExpression(self::RFC3339, $replayed['server_now']);
        $this->assertNoInternalIds($replayed);
        $this->assertSame($before, $this->httpDatabaseState($sessionId));

        $current = $this->json($this->dispatch($this->get(
            '/api/bookings/current', ['code' => $created['booking']['code']], $secret
        )), 200);
        $this->assertSame(['ok', 'booking', 'server_now'], array_keys($current));
        $this->assertTrue($current['ok']);
        $this->assertSame($created['booking'], $current['booking']);
        $this->assertMatchesRegularExpression(self::RFC3339, $current['server_now']);
        $this->assertNoInternalIds($current);
        $this->assertSame($before, $this->httpDatabaseState($sessionId));
    }

    /** @param array<string,mixed> $fields */
    #[DataProvider('forbiddenFieldsProvider')]
    public function testRejectsClientPricingFields(array $fields, string $expectedField): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        // Cả thiếu hold_code cũng phải ưu tiên forbidden_field trước invalid_request (D7).
        foreach ([$fields + ['hold_code' => $hold['code']], $fields] as $post) {
            $before = $this->httpDatabaseState($sessionId);
            $body = $this->assertError($this->dispatch($this->post('/api/bookings', $post, $secret, $token)), 400, 'forbidden_field');
            $this->assertSame($expectedField, $body['field']);
            $this->assertSame($before, $this->httpDatabaseState($sessionId));
        }
    }

    /** @return array<string,array{0:array<string,mixed>,1:string}> */
    public static function forbiddenFieldsProvider(): array
    {
        return [
            'price_vnd' => [['price_vnd' => '1'], 'price_vnd'],
            'unit_price_vnd' => [['unit_price_vnd' => '1'], 'unit_price_vnd'],
            'total_vnd' => [['total_vnd' => '1'], 'total_vnd'],
            'subtotal_vnd' => [['subtotal_vnd' => '1'], 'subtotal_vnd'],
            'discount_vnd' => [['discount_vnd' => '1'], 'discount_vnd'],
            'seat_ids' => [['seat_ids' => ['1']], 'seat_ids'],
            'quantity' => [['quantity' => '1'], 'quantity'],
            'user_id' => [['user_id' => '1'], 'user_id'],
            'session_id' => [['session_id' => '1'], 'session_id'],
            'status' => [['status' => 'confirmed'], 'status'],
            'expires_at' => [['expires_at' => '2099-01-01'], 'expires_at'],
            'priority' => [['seat_ids' => ['1'], 'price_vnd' => '1'], 'price_vnd'],
        ];
    }

    public function testMalformedRequestIs422(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        foreach ([[], ['hold_code' => ['not-a-string']]] as $post) {
            $before = $this->httpDatabaseState($sessionId);
            $this->assertError($this->dispatch($this->post('/api/bookings', $post, $secret, $token)), 422, 'invalid_request');
            $this->assertSame($before, $this->httpDatabaseState($sessionId));
        }
    }

    public function testErrorMapping(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->loginCustomer($fx['showtimeId']);
        $this->assertError($this->dispatch($this->post(
            '/api/bookings', ['hold_code' => str_repeat('0', 48)], $secret, $token
        )), 404, 'hold_not_found');

        $expired = $this->createHold($fx, $secret, $token);
        $this->forceExpired($expired['code']);
        $this->assertError($this->dispatch($this->post(
            '/api/bookings', ['hold_code' => $expired['code']], $secret, $token
        )), 410, 'hold_expired');

        $released = $this->createHold($fx, $secret, $token);
        $release = $this->json($this->dispatch($this->post(
            '/api/holds/release', ['code' => $released['code']], $secret, $token
        )), 200);
        $this->assertTrue($release['ok']);
        $this->assertSame('released', $release['status']);
        $this->assertError($this->dispatch($this->post(
            '/api/bookings', ['hold_code' => $released['code']], $secret, $token
        )), 409, 'hold_not_active');

        $closed = $this->createHold($fx, $secret, $token);
        $this->pdo->prepare('UPDATE showtimes SET sales_close_at = ? WHERE id = ?')
            ->execute([$this->at($this->dbNow()->modify('-1 second')), $fx['showtimeId']]);
        $this->assertError($this->dispatch($this->post(
            '/api/bookings', ['hold_code' => $closed['code']], $secret, $token
        )), 409, 'showtime_not_on_sale');
    }

    public function testForeignBookingIsNotFoundOverHttp(): void
    {
        $fx = $this->makeFixture();
        [$ownerSecret, $ownerToken] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $ownerSecret, $ownerToken);
        $created = $this->json($this->dispatch($this->post(
            '/api/bookings', ['hold_code' => $hold['code']], $ownerSecret, $ownerToken
        )), 201);
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $code = $created['booking']['code'];
        foreach ([
            $this->get('/api/bookings/current', ['code' => $code], $secret),
            $this->post('/api/bookings/cancel', ['code' => $code], $secret, $token),
        ] as $request) {
            $before = $this->httpDatabaseState($sessionId);
            $response = $this->dispatch($request);
            $body = $this->assertError($response, 404, 'booking_not_found');
            foreach (['seat_code', 'A1', '75000', '150000'] as $privateValue) {
                $this->assertStringNotContainsString($privateValue, $response->getBody());
            }
            $this->assertNoInternalIds($body);
            $this->assertSame($before, $this->httpDatabaseState($sessionId));
        }
    }

    public function testCancelOverHttp(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->loginCustomer($fx['showtimeId']);
        $hold = $this->createHold($fx, $secret, $token);
        $created = $this->json($this->dispatch($this->post(
            '/api/bookings', ['hold_code' => $hold['code']], $secret, $token
        )), 201);
        $code = $created['booking']['code'];
        foreach (['cancelled', 'already_closed'] as $outcome) {
            $before = $this->httpDatabaseState($sessionId);
            $body = $this->json($this->dispatch($this->post('/api/bookings/cancel', ['code' => $code], $secret, $token)), 200);
            $this->assertSame(['ok', 'outcome', 'booking'], array_keys($body));
            $this->assertTrue($body['ok']);
            $this->assertSame($outcome, $body['outcome']);
            $this->assertSame(['code', 'status'], array_keys($body['booking']));
            $this->assertSame(['code' => $code, 'status' => 'cancelled'], $body['booking']);
            $this->assertNoInternalIds($body);
            if ($outcome === 'already_closed') {
                $this->assertSame($before, $this->httpDatabaseState($sessionId));
            }
        }
        $hold = $this->createHold($fx, $secret, $token);
        $second = $this->json($this->dispatch($this->post(
            '/api/bookings', ['hold_code' => $hold['code']], $secret, $token
        )), 201);
        $this->forceBookingExpired($second['booking']['code']);
        $this->assertError($this->dispatch($this->post(
            '/api/bookings/cancel', ['code' => $second['booking']['code']], $secret, $token
        )), 410, 'booking_expired');
    }

    /** @return array{0:string,1:string,2:int} Cookie, CSRF và id session đã đăng nhập thật. */
    private function loginCustomer(int $showtimeId): array
    {
        $email = 'holdtest-' . bin2hex(random_bytes(8)) . '@example.com';
        $userId = $this->seedUserFixture($email, 'Passw0rd!booking', 'Khách API booking', '0900000000');
        $this->trackUserId($userId);
        [$guestSecret, $guestToken] = $this->startGuest($showtimeId);
        $login = $this->dispatch(Request::forTest('POST', '/login', post: [
            'email' => $email, 'password' => 'Passw0rd!booking', '_token' => $guestToken,
        ], cookies: ['cinema_session' => $guestSecret]));
        $this->assertSame(302, $login->getStatus(), $login->getBody());
        $secret = $this->cookieSecret($login);
        $this->assertNotNull($secret);
        $this->assertNotSame($guestSecret, $secret);
        $sessionId = $this->trackSessionBySecret($secret);
        $body = $this->json($this->dispatch($this->get(
            '/api/holds/current', ['showtime_id' => (string) $showtimeId, 'start' => '1'], $secret
        )), 200);
        $this->assertIsString($body['csrf_token']);
        $row = $this->pdo->prepare('SELECT user_id FROM user_sessions WHERE id = ?');
        $row->execute([$sessionId]);
        $this->assertSame($userId, (int) $row->fetchColumn());
        return [$secret, $body['csrf_token'], $sessionId];
    }

    /**
     * @param array{showtimeId:int,roomId:int,seats:list<int>} $fx
     * @return array<string,mixed>
     */
    private function createHold(array $fx, string $secret, string $token): array
    {
        $body = $this->json($this->dispatch($this->post('/api/holds', [
            'showtime_id' => (string) $fx['showtimeId'],
            'seat_ids' => [(string) $fx['seats'][1], (string) $fx['seats'][0]],
        ], $secret, $token)), 201);
        $this->assertTrue($body['ok']);
        return $body['hold'];
    }

    /**
     * Chỉ bỏ biến động do refresh của đúng actor; mọi dữ liệu khác vẫn so nguyên văn (r3).
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function bookingCountForShowtime(int $showtimeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM bookings WHERE showtime_id = ?');
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    private function httpDatabaseState(int $sessionId): array
    {
        $state = $this->databaseState();
        $matched = 0;
        foreach ($state['user_sessions'] as &$row) {
            if ((int) $row['id'] === $sessionId) {
                $row['expires_at'] = null;
                $row['updated_at'] = null;
                $matched++;
            }
        }
        unset($row);
        $this->assertSame(1, $matched, 'Snapshot phải có đúng một session gửi request.');
        return $state;
    }

    /** @param array<string,mixed> $booking */
    private function assertBookingPayload(array $booking, int $total): void
    {
        $this->assertSame([
            'code', 'status', 'expires_at', 'subtotal_vnd', 'discount_vnd', 'total_vnd', 'items', 'concessions',
        ], array_keys($booking));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{48}\z/D', $booking['code']);
        $this->assertSame('pending_payment', $booking['status']);
        $this->assertMatchesRegularExpression(self::RFC3339, $booking['expires_at']);
        $this->assertSame($total, $booking['subtotal_vnd']);
        $this->assertSame(0, $booking['discount_vnd']);
        $this->assertSame($total, $booking['total_vnd']);
        $this->assertSame([], $booking['concessions']);
        $this->assertCount(2, $booking['items']);
        foreach ($booking['items'] as $index => $item) {
            $this->assertSame(['seat_code', 'seat_type', 'price_vnd'], array_keys($item));
            $this->assertSame('A' . ($index + 1), $item['seat_code']);
            $this->assertSame('Ghế hold test', $item['seat_type']);
            $this->assertSame($index === 0 ? 75000 : 120000, $item['price_vnd']);
        }
    }

    /** @return array{0:string,1:string} */
    private function startGuest(int $showtimeId): array
    {
        $response = $this->dispatch(Request::forTest('GET', '/api/holds/current', query: [
            'showtime_id' => (string) $showtimeId, 'start' => '1',
        ]));
        $body = $this->json($response, 200);
        $secret = $this->cookieSecret($response);
        $this->assertNotNull($secret);
        $this->trackSessionBySecret($secret);
        $this->assertIsString($body['csrf_token']);
        return [$secret, $body['csrf_token']];
    }

    /** @param array<string,mixed> $query */
    private function get(string $path, array $query, string $secret): Request
    {
        return Request::forTest('GET', $path, query: $query, cookies: ['cinema_session' => $secret]);
    }

    /** @param array<string,mixed> $post */
    private function post(string $path, array $post, string $secret, ?string $token): Request
    {
        $server = $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token];
        return Request::forTest('POST', $path, post: $post, server: $server, cookies: ['cinema_session' => $secret]);
    }

    /** @param array<string,mixed> $post */
    private function postWithIdempotencyKey(array $post, string $secret, string $token, string $key): Request
    {
        return Request::forTest('POST', '/api/bookings', post: $post, server: [
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_IDEMPOTENCY_KEY' => $key,
        ], cookies: ['cinema_session' => $secret]);
    }

    private function dispatch(Request $request): Response
    {
        $response = $this->dispatchLegacy($request, $this->pdo);

        // Giữ assertion cũ: Router cũ trả chuỗi (404/405 công khai) nghĩa là route không khớp.
        $this->assertFalse($this->legacyLastResultWasString, 'Router cũ trả chuỗi thay vì Response.');

        return $response;
    }

    /** @return array<string,mixed> */
    private function json(Response $response, int $status): array
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame(self::JSON, $response->getHeaders()['Content-Type'] ?? null);
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    /** @return array<string,mixed> */
    private function assertError(Response $response, int $status, string $error): array
    {
        $body = $this->json($response, $status);
        $this->assertFalse($body['ok']);
        $this->assertSame($error, $body['error']);
        return $body;
    }

    /** @param array<string,mixed> $payload */
    private function assertNoInternalIds(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertNotSame('id', $key);
                $this->assertFalse(str_ends_with($key, '_id'), 'Không trả id nội bộ: ' . $key);
                $this->assertNotSame('public_code', $key);
            }
            if (is_array($value)) {
                $this->assertNoInternalIds($value);
            }
        }
    }

    private function cookieSecret(Response $response): ?string
    {
        $header = (string) ($response->getHeaders()['Set-Cookie'] ?? '');
        foreach (explode(';', $header) as $part) {
            if (str_starts_with(trim($part), 'cinema_session=')) {
                $value = trim(substr(trim($part), strlen('cinema_session=')));
                return $value === '' ? null : $value;
            }
        }
        return null;
    }
}
