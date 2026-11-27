<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Core\Database;
use App\Services\HoldException;
use App\Services\HoldService;
use App\Services\IdempotencyClaim;
use App\Services\IdempotencyService;
use App\Services\StaleIdempotencyLease;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * HoldService::create nhận claim idempotency (completion cùng commit với hold) và
 * HoldService::replay dựng lại kết quả theo trạng thái HIỆN TẠI của hold, chỉ đọc (F1a S4).
 *
 * @group integration
 */
final class HoldIdempotencyServiceTest extends TestCase
{
    use HoldFixtureTrait;

    private const ROUTE = 'POST /api/holds';

    private HoldService $holds;
    private IdempotencyService $idempotency;
    /** @var list<PDO> connection phụ do test mở; đóng trước cleanup */
    private array $extraPdos = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $database = new Database(null, $this->pdo);
        $this->holds = new HoldService($database);
        $this->idempotency = new IdempotencyService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        foreach ($this->extraPdos as $pdo) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $this->extraPdos = [];
        $this->tearDownHoldFixture('HoldIdempotencyServiceTest');
    }

    public function testCreateWithClaimCompletesKeyInSameCommit(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $seats = [$fx['seats'][0], $fx['seats'][1]];
        $claim = $this->claimFor($this->idempotency, $session, 'svc-create-' . bin2hex(random_bytes(4)), $fx['showtimeId'], $seats);

        $view = $this->holds->create($session, $fx['showtimeId'], $seats, $claim);

        $this->assertSame(HoldService::CREATED, $view['outcome']);
        $key = $this->idempotencyRow((int) $claim->id);
        $this->assertSame('completed', $key['status']);
        $this->assertSame('seat_hold', $key['resource_type']);
        $this->assertSame((int) $this->holdByCode($view['publicCode'])['id'], (int) $key['resource_id']);
        $this->assertSame(201, (int) $key['http_status']);
        $this->assertNull($key['lease_token']);
    }

    public function testExistingOutcomeCompletesWith200(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $seats = [$fx['seats'][2]];
        $first = $this->holds->create($session, $fx['showtimeId'], $seats);
        $claim = $this->claimFor($this->idempotency, $session, 'svc-existing-' . bin2hex(random_bytes(4)), $fx['showtimeId'], $seats);

        $view = $this->holds->create($session, $fx['showtimeId'], $seats, $claim);

        $this->assertSame(HoldService::EXISTING, $view['outcome']);
        $this->assertSame($first['publicCode'], $view['publicCode']);
        $key = $this->idempotencyRow((int) $claim->id);
        $this->assertSame('completed', $key['status']);
        $this->assertSame(200, (int) $key['http_status']);
        $this->assertSame((int) $this->holdByCode($first['publicCode'])['id'], (int) $key['resource_id']);
    }

    public function testCreateRejectsClaimThatIsNotClaimed(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $error = $this->caught(fn () => $this->holds->create($session, $fx['showtimeId'], [$fx['seats'][0]], IdempotencyClaim::inProgress()));

        $this->assertInstanceOf(LogicException::class, $error);
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
    }

    /** Chủ lease A bị B tiếp quản: A không commit được hold; B tạo đúng một hold và key trỏ tới hold của B. */
    public function testStaleLeaseOwnerCannotComplete(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $seats = [$fx['seats'][3], $fx['seats'][4]];
        $key = 'svc-stale-' . bin2hex(random_bytes(4));
        $pdoB = $this->secondPdo();
        $holdsB = new HoldService(new Database(null, $pdoB));
        $idempotencyB = new IdempotencyService(LaravelConnection::on($pdoB));

        $claimA = $this->claimFor($this->idempotency, $session, $key, $fx['showtimeId'], $seats);
        $this->forceLeaseExpired((int) $claimA->id);
        $claimB = $this->claimFor($idempotencyB, $session, $key, $fx['showtimeId'], $seats);
        $this->assertSame(IdempotencyClaim::CLAIMED, $claimB->outcome);

        $error = $this->caught(fn () => $this->holds->create($session, $fx['showtimeId'], $seats, $claimA));

        $this->assertInstanceOf(StaleIdempotencyLease::class, $error, (string) $error?->getMessage());
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(0, $this->holdCount($fx['showtimeId']), 'Hold của chủ cũ phải bị rollback.');
        $this->assertSame(10, $this->availableCount($fx['showtimeId']));

        $viewB = $holdsB->create($session, $fx['showtimeId'], $seats, $claimB);

        $this->assertSame(HoldService::CREATED, $viewB['outcome']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
        $row = $this->idempotencyRow((int) $claimA->id);
        $this->assertSame('completed', $row['status']);
        $this->assertSame((int) $this->holdByCode($viewB['publicCode'])['id'], (int) $row['resource_id']);
    }

    /** F1: complete() lỗi rồi rollback cũng lỗi ⇒ message và context không mang SQL hay lease token. */
    public function testDoubleFaultAroundCompleteKeepsBindingsOutOfMessages(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $seats = [$fx['seats'][1], $fx['seats'][2]];
        $claim = $this->claimFor($this->idempotency, $session, 'svc-double-' . bin2hex(random_bytes(4)), $fx['showtimeId'], $seats);
        $fault = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $fault->query('SELECT DATABASE()')->fetchColumn());
        $this->extraPdos[] = $fault;
        $fault->failExecute("/SET\\s+status\\s*=\\s*'completed'/", 1, 1205);
        $fault->failNextRollback();

        $error = $this->caught(fn () => (new HoldService(new Database(null, $fault)))->create($session, $fx['showtimeId'], $seats, $claim));

        $this->assertInstanceOf(HoldException::class, $error);
        $this->assertSame(HoldException::ROLLBACK_FAILED, $error->reason());
        $this->assertStringContainsString('1205', $error->context()['original_error']);
        $text = $error->getMessage() . ' ' . implode(' ', array_map('strval', $error->context()));
        $this->assertStringNotContainsString('idempotency_keys', $text);
        $this->assertStringNotContainsString((string) $claim->leaseToken, $text);
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    /** Lỗi nghiệp vụ trong create ⇒ rollback; service KHÔNG fail key (đó là việc controller). */
    public function testHoldErrorRollsBackAndKeepsKeyProcessing(): void
    {
        $fx = $this->makeFixture();
        $this->holds->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][5]]);
        $session = $this->makeSession();
        $seats = [$fx['seats'][5], $fx['seats'][6]];
        $claim = $this->claimFor($this->idempotency, $session, 'svc-busy-' . bin2hex(random_bytes(4)), $fx['showtimeId'], $seats);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $error = $this->caught(fn () => $this->holds->create($session, $fx['showtimeId'], $seats, $claim));

        $this->assertInstanceOf(HoldException::class, $error);
        $this->assertSame(HoldException::SEATS_UNAVAILABLE, $error->reason());
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
        $row = $this->idempotencyRow((int) $claim->id);
        $this->assertSame('processing', $row['status']);
        $this->assertSame($claim->leaseToken, $row['lease_token']);
        $this->assertNull($row['http_status']);
    }

    /** Replay hold còn sống: outcome theo status đã lưu, đúng hold/hạn/ghế; không ghi inventory hay key. */
    public function testReplayOfLiveHoldKeepsStoredOutcomeWithoutWriting(): void
    {
        $fx = $this->makeFixture();
        foreach ([201 => HoldService::CREATED, 200 => HoldService::EXISTING] as $status => $outcome) {
            $session = $this->makeSession();
            $seats = $status === 201 ? [$fx['seats'][0], $fx['seats'][1]] : [$fx['seats'][2], $fx['seats'][3]];
            if ($status === 200) {
                $this->holds->create($session, $fx['showtimeId'], $seats);
            }
            $claim = $this->claimFor($this->idempotency, $session, "svc-replay-{$status}-" . bin2hex(random_bytes(4)), $fx['showtimeId'], $seats);
            $created = $this->holds->create($session, $fx['showtimeId'], $seats, $claim);
            $holdId = (int) $this->holdByCode($created['publicCode'])['id'];
            $before = $this->inventorySnapshot($fx['showtimeId']);
            $keyBefore = $this->idempotencyRow((int) $claim->id);

            $view = $this->holds->replay($session, $holdId, $status);

            $this->assertSame($outcome, $view['outcome'], "[{$status}]");
            $this->assertSame('active', $view['status']);
            $this->assertSame($created['publicCode'], $view['publicCode']);
            $this->assertSame($created['expiresAt'], $view['expiresAt']);
            $this->assertSame($created['hardExpiresAt'], $view['hardExpiresAt']);
            $this->assertSame($seats, $view['seatIds']);
            $this->assertSame($fx['showtimeId'], $view['showtimeId']);
            $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']), "[{$status}] replay không ghi inventory.");
            $this->assertSame($keyBefore, $this->idempotencyRow((int) $claim->id), "[{$status}] replay không ghi key.");
        }
    }

    public function testReplayAfterReleaseReportsReleasedWithEmptySeats(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        [$holdId, $created] = $this->createWithKey($session, $fx['showtimeId'], [$fx['seats'][7]]);
        $this->holds->release($session, $created['publicCode']);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $view = $this->holds->replay($session, $holdId, 201);

        $this->assertSame('released', $view['status']);
        $this->assertSame([], $view['seatIds']);
        $this->assertSame(HoldService::CREATED, $view['outcome']);
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][7])['status']);
    }

    /** Hold đã bị dọn bằng đường thật của CLI ⇒ replay báo expired, không hồi sinh, không gán lại ghế. */
    public function testReplayAfterExpiryCleanupReportsExpired(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        [$holdId, $created] = $this->createWithKey($session, $fx['showtimeId'], [$fx['seats'][8]]);
        $this->forceExpired($created['publicCode']);
        $this->assertSame(1, $this->holds->expireDueHolds($fx['showtimeId']));
        $this->assertSame('expired', $this->holdByCode($created['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][8])['status']);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $view = $this->holds->replay($session, $holdId, 201);

        $this->assertSame('expired', $view['status']);
        $this->assertSame([], $view['seatIds']);
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
    }

    /** Hold quá hạn nhưng chưa được dọn (DB vẫn active, ghế held) ⇒ status hiệu lực expired; replay không tự dọn. */
    public function testReplayOfUnsweptExpiredHoldReportsExpiredWithoutWriting(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        [$holdId, $created] = $this->createWithKey($session, $fx['showtimeId'], [$fx['seats'][9]]);
        $this->forceExpired($created['publicCode']);
        $before = $this->inventorySnapshot($fx['showtimeId']);

        $view = $this->holds->replay($session, $holdId, 201);

        $this->assertSame('expired', $view['status']);
        $this->assertSame($before, $this->inventorySnapshot($fx['showtimeId']));
        $this->assertSame('active', $this->holdByCode($created['publicCode'])['status']);
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][9])['status']);
    }

    /**
     * Release của connection khác commit đúng lúc replay vừa đọc hold (trước khi đọc tiếp): replay phải trả
     * nguyên trạng thái trước HOẶC nguyên trạng thái sau commit, không bao giờ trộn (vd `active` + ghế rỗng).
     */
    public function testReplayIsNotTornByConcurrentRelease(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        [$holdId, $created] = $this->createWithKey($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);

        $this->assertReplayNotTorn($session, $holdId, function () use ($session, $created): void {
            $this->assertSame('released', $this->holds->release($session, $created['publicCode'])['status']);
        }, 'released');
    }

    /** Như trên với dọn hold quá hạn (đường thật của CLI) commit đồng thời. */
    public function testReplayIsNotTornByConcurrentExpiry(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        [$holdId, $created] = $this->createWithKey($session, $fx['showtimeId'], [$fx['seats'][2], $fx['seats'][3]]);
        $this->forceExpired($created['publicCode']);

        $this->assertReplayNotTorn($session, $holdId, function () use ($fx): void {
            $this->assertSame(1, $this->holds->expireDueHolds($fx['showtimeId']));
        }, 'expired');
    }

    public function testReplayOfOtherSessionsHoldIsInconsistent(): void
    {
        $fx = $this->makeFixture();
        [$holdId] = $this->createWithKey($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);

        $error = $this->caught(fn () => $this->holds->replay($this->makeSession(), $holdId, 201));

        $this->assertInstanceOf(HoldException::class, $error);
        $this->assertSame(HoldException::INCONSISTENT_STATE, $error->reason());
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /** @param list<int> $seats */
    private function claimFor(IdempotencyService $service, int $session, string $key, int $showtimeId, array $seats): IdempotencyClaim
    {
        sort($seats);
        return $service->claim(
            IdempotencyService::sessionScope($session),
            self::ROUTE,
            $key,
            IdempotencyService::hashPayload(['showtime_id' => $showtimeId, 'seat_ids' => $seats])
        );
    }

    /**
     * @param list<int> $seats
     * @return array{0:int,1:array<string,mixed>} id hold nội bộ + view của create
     */
    private function createWithKey(int $session, int $showtimeId, array $seats): array
    {
        $claim = $this->claimFor($this->idempotency, $session, 'svc-k-' . bin2hex(random_bytes(6)), $showtimeId, $seats);
        $view = $this->holds->create($session, $showtimeId, $seats, $claim);
        $this->assertSame(HoldService::CREATED, $view['outcome']);
        return [(int) $this->holdByCode($view['publicCode'])['id'], $view];
    }

    /**
     * Replay chạy trên connection tiêm hook (FaultInjectingPdo); ngay sau statement đầu tiên đọc `seat_holds`
     * của replay, `$concurrentCommit` commit thay đổi bằng connection fixture. Kết quả phải bằng đúng view trước
     * hoặc sau commit (bỏ `serverNow`), và view sau phải mang `$postStatus` (commit thật đã xảy ra).
     */
    private function assertReplayNotTorn(int $session, int $holdId, callable $concurrentCommit, string $postStatus): void
    {
        $comparable = static function (array $view): array {
            unset($view['serverNow']);
            return $view;
        };
        $pre = $comparable($this->holds->replay($session, $holdId, 201));
        $fault = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: ''
        );
        $this->assertSame('cinema_booking_test', (string) $fault->query('SELECT DATABASE()')->fetchColumn());
        $this->extraPdos[] = $fault;
        $fired = false;
        $fault->afterExecute('/FROM\s+seat_holds/', function () use ($concurrentCommit, &$fired): void {
            $concurrentCommit();
            $fired = true;
        });

        $view = $comparable((new HoldService(new Database(null, $fault)))->replay($session, $holdId, 201));

        $this->assertTrue($fired, 'Commit đồng thời phải chen vào sau statement đọc seat_holds của replay.');
        $this->assertFalse($fault->inTransaction());
        $post = $comparable($this->holds->replay($session, $holdId, 201));
        $this->assertSame($postStatus, $post['status'], 'Commit đồng thời phải đã thật sự xảy ra.');
        $this->assertNotSame($pre, $post);
        $this->assertContains($view, [$pre, $post], 'Replay trả trạng thái bị xé: ' . json_encode(['view' => $view, 'pre' => $pre, 'post' => $post]));
    }

    private function secondPdo(): PDO
    {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db', getenv('CINEMA_DB_PORT') ?: '3306'),
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->extraPdos[] = $pdo;
        return $pdo;
    }

    private function caught(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }
}
