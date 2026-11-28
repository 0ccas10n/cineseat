<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use App\Services\HoldService;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\DispatchesHttp;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * `POST /api/holds` có header `Idempotency-Key` qua route thật (F1a S5, ca H04 +
 * Review Focus của plan F1a): replay theo trạng thái hiện tại, conflict/in-progress, nhả key sau
 * lỗi 4xx xác định, và commit không xác định qua fault seam (FaultInjectingPdo).
 *
 * @group integration
 */
final class HoldIdempotencyApiTest extends TestCase
{
    use HoldFixtureTrait;
    use DispatchesHttp;

    private const JSON = 'application/json; charset=utf-8';
    private const ROUTE = 'POST /api/holds';
    /** Câu IODKU của IdempotencyKey (rate limiter cũng có IODKU nên regex chỉ định đúng bảng). */
    private const CLAIM_SQL = '/INSERT INTO idempotency_keys/';

    /** @var array<string,mixed> */
    private array $appConfig;
    private HoldService $service;
    /** @var list<FaultInjectingPdo> */
    private array $faultPdos = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        foreach ($this->faultPdos as $fault) {
            if ($fault->inTransaction()) {
                $this->cleanupBlocked = 'fault PDO còn transaction mở';
            }
        }
        $this->faultPdos = [];
        $this->tearDownHoldFixture('HoldIdempotencyApiTest');
    }

    /** H04: cùng key + cùng payload (thứ tự ghế đảo) ⇒ đúng hold cũ, header replay, không id nội bộ. */
    public function testSameKeyReplaysSameHold(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();

        $first = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]], $secret, $token, $key));
        $created = $this->json($first, 201);
        $this->assertSame('created', $created['outcome']);
        $this->assertArrayNotHasKey('Idempotent-Replayed', $first->getHeaders());

        $second = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][1], $fx['seats'][0]], $secret, $token, $key));
        $replayed = $this->json($second, 201);

        $this->assertSame('true', $second->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame('created', $replayed['outcome']);
        $this->assertSame($created['hold']['code'], $replayed['hold']['code']);
        $this->assertSame('active', $replayed['hold']['status']);
        $this->assertSame([$fx['seats'][0], $fx['seats'][1]], $replayed['hold']['seat_ids']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
        $this->assertNoInternalIds($replayed);
        $this->assertStringNotContainsString('lease_token', $second->getBody());
        $this->assertStringNotContainsString('"id"', $second->getBody());
    }

    public function testReplayOfExistingOutcomeKeeps200(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][2]], $secret, $token)), 201);
        $key = $this->newKey();

        $this->assertSame('existing', $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][2]], $secret, $token, $key)), 200)['outcome']);
        $again = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][2]], $secret, $token, $key));

        $this->assertSame('existing', $this->json($again, 200)['outcome']);
        $this->assertSame('true', $again->getHeaders()['Idempotent-Replayed'] ?? null);
    }

    /** H04: cùng key, khác payload ⇒ 409 idempotency_key_reused; ghế của payload sau không bị giữ. */
    public function testSameKeyDifferentPayloadIs409(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][0]], $secret, $token, $key)), 201);

        $this->assertError($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][1]], $secret, $token, $key)), 409, 'idempotency_key_reused');

        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][1])['status']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
    }

    /** H04: replay không gia hạn hold, không đổi hạn ghế, không đổi TTL của key. */
    public function testReplayDoesNotExtendTtl(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $first = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][3]], $secret, $token, $key)), 201);
        $holdBefore = $this->holdByCode($first['hold']['code']);
        $seatBefore = $this->seat($fx['showtimeId'], $fx['seats'][3]);
        $keyBefore = $this->keyRow($sessionId, $key);
        usleep(20_000);

        $second = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][3]], $secret, $token, $key)), 201);

        $this->assertSame($first['hold']['expires_at'], $second['hold']['expires_at']);
        $this->assertSame($first['hold']['hard_expires_at'], $second['hold']['hard_expires_at']);
        $this->assertSame($holdBefore, $this->holdByCode($first['hold']['code']));
        $this->assertSame($seatBefore, $this->seat($fx['showtimeId'], $fx['seats'][3]));
        $this->assertSame($keyBefore, $this->keyRow($sessionId, $key));
    }

    public function testReplayAfterReleaseIs200Released(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $created = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][4]], $secret, $token, $key)), 201);
        $this->json($this->dispatch($this->post('/api/holds/release', ['code' => $created['hold']['code']], $secret, $token)), 200);

        $response = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][4]], $secret, $token, $key));
        $body = $this->json($response, 200);

        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame('created', $body['outcome']);
        $this->assertSame('released', $body['hold']['status']);
        $this->assertSame([], $body['hold']['seat_ids']);
        $this->assertSame($created['hold']['code'], $body['hold']['code']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][4])['status']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']), 'Không tạo hold mới.');
    }

    public function testReplayAfterExpiryCleanupIs410(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $created = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][5]], $secret, $token, $key)), 201);
        $this->forceExpired($created['hold']['code']);
        $this->assertSame(1, $this->service->expireDueHolds($fx['showtimeId']));

        $response = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][5]], $secret, $token, $key));

        $this->assertError($response, 410, 'hold_expired');
        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame('expired', $this->holdByCode($created['hold']['code'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][5])['status']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
        $this->assertSame('completed', $this->keyRow($sessionId, $key)['status']);
    }

    public function testReplayOfUnsweptExpiredHoldIs410(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $created = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][6]], $secret, $token, $key)), 201);
        $this->forceExpired($created['hold']['code']);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $response = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][6]], $secret, $token, $key));

        $this->assertError($response, 410, 'hold_expired');
        $this->assertSame('true', $response->getHeaders()['Idempotent-Replayed'] ?? null);
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
    }

    public function testInProgressKeyIs409(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $claim = (new IdempotencyService(LaravelConnection::on($this->pdo)))->claim(
            IdempotencyService::sessionScope($sessionId),
            self::ROUTE,
            $key,
            IdempotencyService::hashPayload(['showtime_id' => $fx['showtimeId'], 'seat_ids' => [$fx['seats'][7]]])
        );
        $this->assertSame(IdempotencyClaim::CLAIMED, $claim->outcome);

        $this->assertError($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][7]], $secret, $token, $key)), 409, 'request_in_progress');

        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
        $this->assertSame($claim->leaseToken, $this->keyRow($sessionId, $key)['lease_token']);
    }

    /** Review focus 4: lỗi 4xx xác định nhả key ⇒ retry cùng key sau khi ghế trống không kẹt 409. */
    public function testDefiniteFailureReleasesKeyForRetry(): void
    {
        $fx = $this->makeFixture();
        [$otherSecret, $otherToken] = $this->startGuest($fx['showtimeId']);
        $other = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][8]], $otherSecret, $otherToken)), 201);
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();

        $this->assertError($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][8]], $secret, $token, $key)), 409, 'seats_unavailable');
        $row = $this->keyRow($sessionId, $key);
        $this->assertSame('failed', $row['status']);
        $this->assertSame(409, (int) $row['http_status']);
        $this->assertNull($row['lease_token']);

        $this->json($this->dispatch($this->post('/api/holds/release', ['code' => $other['hold']['code']], $otherSecret, $otherToken)), 200);
        $retry = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][8]], $secret, $token, $key)), 201);

        $this->assertSame('created', $retry['outcome']);
        $this->assertSame('completed', $this->keyRow($sessionId, $key)['status']);
    }

    /** Review focus 5: commit business không xác định ⇒ 503, KHÔNG fail; retry trước hạn ⇒ 409; sau hạn ⇒ takeover. */
    public function testCommitOutcomeUnknownDoesNotCallFail(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $fault = $this->faultPdo();
        $fault->failNextCommit('rollback_then_throw', $this->whenKeyCompleted($key));

        $this->assertError($this->dispatchOn($fault, $this->createRequest($fx['showtimeId'], [$fx['seats'][0]], $secret, $token, $key)), 503, 'commit_outcome_unknown');

        $this->assertFalse($fault->inTransaction());
        $row = $this->keyLive($sessionId, $key);
        $this->assertSame('processing', $row['status'], 'Không được gọi fail() khi commit không xác định.');
        $this->assertNull($row['http_status']);
        $this->assertSame(16, strlen((string) $row['lease_token']));
        $this->assertSame(1, (int) $row['lease_live']);
        $token0 = $row['lease_token'];
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);

        $this->assertError($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][0]], $secret, $token, $key)), 409, 'request_in_progress');
        $this->assertSame($token0, $this->keyRow($sessionId, $key)['lease_token']);
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));

        $this->forceLeaseExpired((int) $row['id']);
        $this->assertSame('created', $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][0]], $secret, $token, $key)), 201)['outcome']);
        $after = $this->keyRow($sessionId, $key);
        $this->assertSame('completed', $after['status']);
        $this->assertNull($after['lease_token']);
    }

    /** Review focus 5: mất ACK commit business ⇒ 503 nhưng dữ liệu đã ghi; retry ⇒ replay đúng hold. */
    public function testLostCommitAckThenRetryReplays(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $fault = $this->faultPdo();
        $fault->failNextCommit('commit_then_throw', $this->whenKeyCompleted($key));

        $this->assertError($this->dispatchOn($fault, $this->createRequest($fx['showtimeId'], [$fx['seats'][1]], $secret, $token, $key)), 503, 'commit_outcome_unknown');

        $this->assertFalse($fault->inTransaction());
        $this->assertSame('completed', $this->keyRow($sessionId, $key)['status']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
        $retry = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][1]], $secret, $token, $key));
        $body = $this->json($retry, 201);
        $this->assertSame('true', $retry->getHeaders()['Idempotent-Replayed'] ?? null);
        $hold = $this->pdo->prepare('SELECT public_code FROM seat_holds WHERE showtime_id = ?');
        $hold->execute([$fx['showtimeId']]);
        $this->assertSame((string) $hold->fetchColumn(), $body['hold']['code']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
    }

    /** Lỗi trong claim (deadlock tiêm 1 lần) ⇒ 503 service_unavailable, business không chạy. */
    public function testClaimFailureIs503WithoutBusinessWrite(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $fault = $this->faultPdo();
        $fault->failExecute(self::CLAIM_SQL, 1, 1213);

        $this->assertError($this->dispatchOn($fault, $this->createRequest($fx['showtimeId'], [$fx['seats'][2]], $secret, $token, $this->newKey())), 503, 'service_unavailable');

        $this->assertSame(1, $fault->executeCount(self::CLAIM_SQL));
        $this->assertFalse($fault->inTransaction());
        $this->assertSame(0, $this->keyCount($sessionId));
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    /** F1c: lỗi 503 khi claim không ghi idempotency key, cookie secret hay CSRF token vào error log. */
    public function testClaimFailure503DoesNotLogRequestSecrets(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();
        $fault = $this->faultPdo();
        $fault->failExecute(self::CLAIM_SQL, 1, 1213);

        $tmp = tempnam(sys_get_temp_dir(), 'f1c-hold-');
        $this->assertNotFalse($tmp);
        $previous = ini_set('error_log', $tmp);
        try {
            $response = $this->dispatchOn($fault, $this->createRequest($fx['showtimeId'], [$fx['seats'][2]], $secret, $token, $key));
            $log = (string) file_get_contents($tmp);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            unlink($tmp);
        }

        $this->assertError($response, 503, 'service_unavailable');
        $this->assertStringContainsString('[holds.create.claim] unavailable: class=', $log);
        $this->assertSame(1, $fault->executeCount(self::CLAIM_SQL), 'Lỗi phải được tiêm đúng một lần.');
        $scope = IdempotencyService::sessionScope($sessionId);
        // IODKU bind: scope hash, route, key hash, request hash, lease, lease token, TTL.
        $bound = $fault->injectedBindings();
        $this->assertCount(7, $bound);
        $this->assertSame(hash('sha256', $key, true), $bound[2]);
        $this->assertSame([32, 16], [strlen($bound[3]), strlen($bound[5])]);
        foreach ([
            'idempotency key' => $key,
            'session secret' => $secret,
            'csrf token' => $token,
            'key hash' => hash('sha256', $key, true),
            'key hash hex' => hash('sha256', $key),
            'actor scope hash' => hash('sha256', $scope, true),
            'request hash đã bind' => $bound[3],
            'request hash đã bind (hex)' => bin2hex($bound[3]),
            'lease token đã bind' => $bound[5],
            'lease token đã bind (hex)' => bin2hex($bound[5]),
            'câu SQL kèm binding' => 'idempotency_keys',
        ] as $what => $value) {
            $this->assertStringNotContainsString($value, $log, "{$what} lộ trong error log");
        }
    }

    /** Commit claim hỏng ⇒ 503, connection chung bị bỏ; bước lưu phiên sau đó nối lại và ghi được. */
    public function testClaimCommitFailureStillSavesSession(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);
        $laravelSession = (string) $this->sessionIdFromCookie($secret);
        $this->pdo->prepare('UPDATE sessions SET last_activity = last_activity - 100 WHERE id = ?')->execute([$laravelSession]);
        $activity = function () use ($laravelSession): int {
            $statement = $this->pdo->prepare('SELECT last_activity FROM sessions WHERE id = ?');
            $statement->execute([$laravelSession]);
            return (int) $statement->fetchColumn();
        };
        $before = $activity();
        $this->assertGreaterThan(0, $before);
        $key = $this->newKey();
        $hex = bin2hex(hash('sha256', $key, true));
        $fired = false;
        $fault = $this->faultPdo();
        // Commit đầu tiên thấy hàng key `processing` trong tx là commit của claim.
        $fault->failNextCommit('throw_keep_open', static function (PDO $pdo) use ($hex, &$fired): bool {
            $claiming = (int) $pdo->query(
                "SELECT COUNT(*) FROM idempotency_keys WHERE key_hash = UNHEX('{$hex}') AND status = 'processing'"
            )->fetchColumn() === 1;
            $fired = $fired || $claiming;
            return $claiming;
        });

        $response = $this->dispatchOn($fault, $this->createRequest($fx['showtimeId'], [$fx['seats'][2]], $secret, $token, $key));

        $this->assertTrue($fired, 'Lỗi commit phải thật sự được tiêm.');
        $this->assertError($response, 503, 'service_unavailable');
        $this->assertFalse($fault->inTransaction());
        $events = $fault->events();
        $commits = array_keys($events, 'COMMIT', true);
        $this->assertNotEmpty($commits);
        $failed = end($commits);
        $this->assertNotEmpty(
            preg_grep('/\Aselect .* from `sessions`/i', array_slice($events, 0, $failed)),
            'Trước claim, phiên được đọc trên chính PDO bị tiêm lỗi.'
        );
        $this->assertSame(['ROLLBACK'], array_slice($events, $failed + 1), 'PDO hỏng không được dùng lại để ghi phiên.');
        $this->assertGreaterThan($before, $activity(), 'Phiên phải được ghi trên kết nối mới, ngoài tx hỏng.');
        $this->assertSame(0, $this->keyCount($sessionId));
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    /** Commit nghiệp vụ hỏng khi transaction còn mở ⇒ PDO đó chỉ được rollback, phiên ghi ở kết nối mới. */
    public function testBusinessCommitFailureStillSavesSession(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token] = $this->startGuest($fx['showtimeId']);
        $laravelSession = (string) $this->sessionIdFromCookie($secret);
        $this->pdo->prepare('UPDATE sessions SET last_activity = last_activity - 100 WHERE id = ?')->execute([$laravelSession]);
        $activity = function () use ($laravelSession): int {
            $statement = $this->pdo->prepare('SELECT last_activity FROM sessions WHERE id = ?');
            $statement->execute([$laravelSession]);
            return (int) $statement->fetchColumn();
        };
        $before = $activity();
        $showtimeId = $fx['showtimeId'];
        $fired = false;
        $fault = $this->faultPdo();
        // Commit đầu tiên thấy hold trong tx là commit của business tx.
        $fault->failNextCommit('throw_keep_open', static function (PDO $pdo) use ($showtimeId, &$fired): bool {
            $holding = (int) $pdo->query("SELECT COUNT(*) FROM seat_holds WHERE showtime_id = {$showtimeId}")->fetchColumn() === 1;
            $fired = $fired || $holding;
            return $holding;
        });

        $response = $this->dispatchOn($fault, $this->createRequest($showtimeId, [$fx['seats'][4]], $secret, $token));

        $this->assertTrue($fired, 'Lỗi commit phải thật sự được tiêm.');
        $this->assertError($response, 503, 'commit_outcome_unknown');
        $this->assertFalse($fault->inTransaction());
        $events = $fault->events();
        $commits = array_keys($events, 'COMMIT', true);
        $this->assertNotEmpty($commits);
        $this->assertSame(['ROLLBACK'], array_slice($events, end($commits) + 1));
        $this->assertGreaterThan($before, $activity(), 'Phiên phải được ghi trên kết nối mới.');
        $this->assertSame(0, $this->holdCount($showtimeId));
        $this->assertSame('available', $this->seat($showtimeId, $fx['seats'][4])['status']);
    }

    public function testInvalidIdempotencyKeyIs422(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);

        foreach (['short', str_repeat('a', 129), 'a b c d e'] as $key) {
            $this->assertError($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][3]], $secret, $token, $key)), 422, 'invalid_idempotency_key');
        }

        $this->assertSame(0, $this->keyCount($sessionId));
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    public function testNoKeyKeepsLegacyBehaviour(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);

        $first = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][4]], $secret, $token));
        $this->assertSame('created', $this->json($first, 201)['outcome']);
        $second = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][4]], $secret, $token));
        $this->assertSame('existing', $this->json($second, 200)['outcome']);

        $this->assertArrayNotHasKey('Idempotent-Replayed', $second->getHeaders());
        $this->assertSame(0, $this->keyCount($sessionId));
    }

    /** Review focus 3: cùng chuỗi key ở hai session ⇒ độc lập, không replay hold của người khác. */
    public function testSameKeyDifferentSessionIsIndependent(): void
    {
        $fx = $this->makeFixture();
        [$secretX, $tokenX] = $this->startGuest($fx['showtimeId']);
        [$secretY, $tokenY] = $this->startGuest($fx['showtimeId']);
        $key = $this->newKey();

        $x = $this->json($this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][5]], $secretX, $tokenX, $key)), 201);
        $y = $this->dispatch($this->createRequest($fx['showtimeId'], [$fx['seats'][6]], $secretY, $tokenY, $key));

        $yBody = $this->json($y, 201);
        $this->assertSame('created', $yBody['outcome']);
        $this->assertArrayNotHasKey('Idempotent-Replayed', $y->getHeaders());
        $this->assertNotSame($x['hold']['code'], $yBody['hold']['code']);
        $this->assertSame(2, $this->holdCount($fx['showtimeId']));
    }

    public function testInvalidBodyWithKeyIs422WithoutClaim(): void
    {
        $fx = $this->makeFixture();
        [$secret, $token, $sessionId] = $this->startGuest($fx['showtimeId']);

        $response = $this->dispatch($this->post('/api/holds', ['showtime_id' => (string) $fx['showtimeId'], 'seat_ids' => '1'], $secret, $token, $this->newKey()));

        $this->assertError($response, 422, 'invalid_request');
        $this->assertSame(0, $this->keyCount($sessionId));
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    private function newKey(): string
    {
        return 'api-' . bin2hex(random_bytes(8));
    }

    /** @param list<int> $seats */
    private function createRequest(int $showtimeId, array $seats, string $secret, string $token, ?string $key = null): Request
    {
        return $this->post('/api/holds', ['showtime_id' => (string) $showtimeId, 'seat_ids' => array_map('strval', $seats)], $secret, $token, $key);
    }

    /** @return array{0:string,1:string,2:int} secret cookie, CSRF token và `user_sessions.id` của guest mới */
    private function startGuest(int $showtimeId): array
    {
        $response = $this->dispatch(Request::forTest('GET', '/api/holds/current', query: ['showtime_id' => (string) $showtimeId, 'start' => '1']));
        $body = $this->json($response, 200);
        $secret = $this->cookieSecret($response);
        $this->assertNotNull($secret, 'start=1 phải phát cookie session.');
        $sessionId = $this->trackSessionBySecret($secret);
        $this->assertIsString($body['csrf_token']);
        return [$secret, $body['csrf_token'], $sessionId];
    }

    /** @param array<string,mixed> $post */
    private function post(string $path, array $post, string $secret, ?string $token, ?string $idempotencyKey = null): Request
    {
        $server = $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token];
        if ($idempotencyKey !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey;
        }
        return Request::forTest('POST', $path, post: $post, server: $server, cookies: ['cinema_session' => $secret]);
    }

    private function dispatch(Request $request): Response
    {
        return $this->dispatchOn($this->pdo, $request);
    }

    /** Dispatch qua routes thật trên `$pdo` (dùng cho FaultInjectingPdo). */
    private function dispatchOn(PDO $pdo, Request $request): Response
    {
        $response = $this->dispatchLegacy($request, $pdo);

        // Giữ assertion cũ: Router cũ trả chuỗi (404/405 công khai) nghĩa là route không khớp.
        $this->assertFalse($this->legacyLastResultWasString, 'Router cũ trả chuỗi thay vì Response.');

        return $response;
    }

    private function faultPdo(): FaultInjectingPdo
    {
        $pdo = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->faultPdos[] = $pdo;
        return $pdo;
    }

    /** Chỉ trúng commit của business tx: lúc đó (trong tx) hàng key của `$key` đã `completed`. */
    private function whenKeyCompleted(string $key): callable
    {
        $hex = bin2hex(hash('sha256', $key, true));
        return static fn (PDO $p): bool => (int) $p->query(
            "SELECT COUNT(*) FROM idempotency_keys WHERE key_hash = UNHEX('{$hex}') AND status = 'completed'"
        )->fetchColumn() === 1;
    }

    /** @return array<string,mixed> */
    private function keyRow(int $sessionId, string $key): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM idempotency_keys WHERE actor_scope_hash = ? AND route = ? AND key_hash = ?');
        $statement->execute([hash('sha256', IdempotencyService::sessionScope($sessionId), true), self::ROUTE, hash('sha256', $key, true)]);
        $row = $statement->fetch();
        $this->assertIsArray($row, 'Không thấy hàng idempotency của key.');
        return $row;
    }

    /** @return array<string,mixed> như keyRow + cờ `lease_live` theo DB now */
    private function keyLive(int $sessionId, string $key): array
    {
        $row = $this->keyRow($sessionId, $key);
        $statement = $this->pdo->prepare('SELECT lease_until > UTC_TIMESTAMP(6) FROM idempotency_keys WHERE id = ?');
        $statement->execute([$row['id']]);
        return $row + ['lease_live' => (int) $statement->fetchColumn()];
    }

    private function keyCount(int $sessionId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM idempotency_keys WHERE actor_scope_hash = ?');
        $statement->execute([hash('sha256', IdempotencyService::sessionScope($sessionId), true)]);
        return (int) $statement->fetchColumn();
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
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach (['hold_id', 'session_id', 'public_code', 'user_id', 'lease_token', 'resource_id'] as $key) {
            $this->assertStringNotContainsString('"' . $key . '"', $encoded);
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
