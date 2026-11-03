<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Core\Database;
use App\Services\HoldException;
use App\Services\HoldService;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Integration test cho HoldService trên MySQL verify cô lập (Task 2–3 của
 * docs/plans/2026-11-03-hold-service.md).
 *
 * Fixture (rạp, phòng 10 ghế, suất, inventory, session) commit trước lời gọi
 * service. Hold do service tạo thuộc suất của test nên dọn theo showtime ID
 * của test; mọi thứ khác dọn đúng ID đã ghi lại, rồi so toàn row với baseline.
 *
 * @group integration
 */
final class HoldServiceTest extends TestCase
{
    use AuthFixtureTrait;

    private const PREFIX = 'holdtest-';
    private const SEATS_PER_ROOM = 10;

    /** Bảng so toàn row trước/sau test; khóa sắp xếp là PK. */
    private const BASELINE_TABLES = [
        'cinemas' => 'id',
        'rooms' => 'id',
        'seat_types' => 'id',
        'seats' => 'id',
        'movies' => 'id',
        'showtimes' => 'id',
        'showtime_seats' => 'showtime_id, seat_id',
        'seat_holds' => 'id',
        'user_sessions' => 'id',
    ];

    private const LOCK_NAME = 'cinema_booking_test:fixture-dml';
    private const LOCK_TIMEOUT_SECONDS = 10;

    private PDO $pdo;
    private HoldService $service;
    /** @var array<string,list<int>> */
    private array $ids = [];
    /** @var array<string,list<array<string,mixed>>> */
    private array $baseline = [];
    private bool $lockHeld = false;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));
        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        $this->pdo = $this->authPdo();
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->service = new HoldService(new Database(null, $this->pdo));
        // Lock giữ trên chính connection làm fixture DML và cleanup; baseline chụp sau khi có lock.
        $this->acquireExclusiveLock();
        $this->baseline = $this->databaseState();
    }

    protected function tearDown(): void
    {
        if (!$this->lockHeld) {
            return;
        }

        $errors = [];
        try {
            if ($this->pdo->inTransaction() && $this->pdo->rollBack() !== true) {
                throw new RuntimeException('rollBack() trả về false.');
            }
            $this->deleteOwned();
            $this->assertSame($this->baseline, $this->databaseState(), 'Cleanup phải trả DB về đúng trạng thái trước test.');
            $this->releaseExclusiveLock();
        } catch (Throwable $e) {
            // Không nhả lock khi chưa xác nhận sạch: lock tự nhả khi connection đóng.
            $errors[] = get_class($e) . ': ' . $e->getMessage();
        }

        if ($errors !== []) {
            error_log('[HoldServiceTest] cleanup: ' . implode(' | ', $errors));
            $this->fail('Cleanup chưa hoàn tất: ' . implode(' | ', $errors));
        }
    }

    // ==============================================================
    // create
    // ==============================================================

    public function testCreateHoldsAllSeatsAtomically(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $before = $this->dbNow();

        $view = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][1], $fx['seats'][0]]);

        $after = $this->dbNow();
        $this->assertSame('created', $view['outcome']);
        $this->assertSame('active', $view['status']);
        $this->assertSame($fx['showtimeId'], $view['showtimeId']);
        $this->assertSame([$fx['seats'][0], $fx['seats'][1]], $view['seatIds'], 'seatIds trả về đã sắp tăng dần.');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{48}\z/', $view['publicCode']);

        $serverNow = $this->utc($view['serverNow']);
        $this->assertGreaterThanOrEqual($before, $serverNow);
        $this->assertLessThanOrEqual($after, $serverNow);
        $this->assertSame($this->at($serverNow->modify('+300 seconds')), $view['expiresAt']);
        $this->assertSame($this->at($serverNow->modify('+900 seconds')), $view['hardExpiresAt']);

        $hold = $this->holdByCode($view['publicCode']);
        $this->assertSame('active', $hold['status']);
        $this->assertSame((string) $session, (string) $hold['session_id']);
        $this->assertSame($view['expiresAt'], $hold['expires_at']);
        $this->assertSame($view['hardExpiresAt'], $hold['hard_expires_at']);

        foreach ([$fx['seats'][0], $fx['seats'][1]] as $seatId) {
            $seat = $this->seat($fx['showtimeId'], $seatId);
            $this->assertSame('held', $seat['status']);
            $this->assertSame((string) $hold['id'], (string) $seat['hold_id']);
            $this->assertSame($view['expiresAt'], $seat['expires_at']);
            $this->assertSame('2', (string) $seat['version']);
        }
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][2])['status']);
    }

    public function testCreateRejectsWhenAnySeatTaken(): void
    {
        $fx = $this->makeFixture();
        $other = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][1]]);
        $session = $this->makeSession();

        $e = $this->rejected(fn () => $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]));

        $this->assertSame(HoldException::SEATS_UNAVAILABLE, $e->reason());
        $this->assertSame([$fx['seats'][1]], $e->context()['seat_ids']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status'], 'Không giữ nửa tập.');
        $this->assertSame((string) $this->holdByCode($other['publicCode'])['id'], (string) $this->seat($fx['showtimeId'], $fx['seats'][1])['hold_id']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']), 'Không tạo hold rác.');
    }

    public function testBlockedSeatIsUnavailable(): void
    {
        $fx = $this->makeFixture();
        $this->pdo->prepare("UPDATE showtime_seats SET status = 'blocked' WHERE showtime_id = ? AND seat_id = ?")
            ->execute([$fx['showtimeId'], $fx['seats'][3]]);

        $e = $this->rejected(fn () => $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][3]]));

        $this->assertSame(HoldException::SEATS_UNAVAILABLE, $e->reason());
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    /** @param \Closure(array<string,mixed>):list<mixed> $seatIds */
    #[DataProvider('invalidSeatSetProvider')]
    public function testCreateValidatesSeatSet(\Closure $seatIds): void
    {
        $fx = $this->makeFixture();
        $other = $this->makeFixture();

        $e = $this->rejected(fn () => $this->service->create($this->makeSession(), $fx['showtimeId'], $seatIds($fx + ['otherSeats' => $other['seats']])));

        $this->assertSame(HoldException::INVALID_SEATS, $e->reason());
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
        $this->assertSame(self::SEATS_PER_ROOM, $this->availableCount($fx['showtimeId']));
    }

    /** @return array<string,array{0:\Closure}> */
    public static function invalidSeatSetProvider(): array
    {
        return [
            'empty' => [static fn (array $fx): array => []],
            'duplicate' => [static fn (array $fx): array => [$fx['seats'][0], $fx['seats'][0]]],
            'nine seats' => [static fn (array $fx): array => array_slice($fx['seats'], 0, 9)],
            'seat of another showtime' => [static fn (array $fx): array => [$fx['seats'][0], $fx['otherSeats'][0]]],
            'zero' => [static fn (array $fx): array => [0]],
            'negative' => [static fn (array $fx): array => [-1]],
            'numeric string' => [static fn (array $fx): array => [(string) $fx['seats'][0]]],
        ];
    }

    #[DataProvider('notOnSaleProvider')]
    public function testCreateRejectsShowtimeNotOnSale(string $status, string $salesOpen, string $salesClose): void
    {
        $fx = $this->makeFixture($status, $salesOpen, $salesClose);

        $e = $this->rejected(fn () => $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]));

        $this->assertSame(HoldException::SHOWTIME_NOT_ON_SALE, $e->reason());
        $this->assertSame(0, $this->holdCount($fx['showtimeId']));
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function notOnSaleProvider(): array
    {
        return [
            'draft' => ['draft', '-1 hour', '+1 day'],
            'cancelled' => ['cancelled', '-1 hour', '+1 day'],
            'closed' => ['closed', '-1 hour', '+1 day'],
            'sales not open yet' => ['open', '+1 hour', '+1 day'],
            'sales closed' => ['open', '-2 days', '-1 minute'],
        ];
    }

    public function testCreateRejectsUnknownShowtime(): void
    {
        $e = $this->rejected(fn () => $this->service->create($this->makeSession(), PHP_INT_MAX, [1]));

        $this->assertSame(HoldException::SHOWTIME_NOT_ON_SALE, $e->reason());
    }

    public function testExpiryCappedBySalesClose(): void
    {
        $fx = $this->makeFixture('open', '-1 hour', '+120 seconds');

        $view = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);

        $salesClose = $this->showtimeColumn($fx['showtimeId'], 'sales_close_at');
        $this->assertSame($salesClose, $view['hardExpiresAt']);
        $this->assertSame($salesClose, $view['expiresAt']);
    }

    public function testCreateSameSetReturnsExistingWithoutExtending(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $first = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);

        $second = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][1], $fx['seats'][0]]);

        $this->assertSame('existing', $second['outcome']);
        $this->assertSame($first['publicCode'], $second['publicCode']);
        $this->assertSame($first['expiresAt'], $second['expiresAt']);
        $this->assertSame($first['hardExpiresAt'], $second['hardExpiresAt']);
        $this->assertSame(1, $this->holdCount($fx['showtimeId']));
    }

    public function testCreateDifferentSetWhileActiveIsRejected(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $first = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);

        $e = $this->rejected(fn () => $this->service->create($session, $fx['showtimeId'], [$fx['seats'][2]]));

        $this->assertSame(HoldException::ACTIVE_HOLD_EXISTS, $e->reason());
        $this->assertSame($first['publicCode'], $e->context()['public_code']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][2])['status']);
    }

    public function testCreateReclaimsExpiredHoldsUnderMutex(): void
    {
        $fx = $this->makeFixture();
        $stale = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $this->forceExpired($stale['publicCode']);

        $view = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);

        $this->assertSame('created', $view['outcome']);
        $this->assertSame('expired', $this->holdByCode($stale['publicCode'])['status']);
        $this->assertSame((string) $this->holdByCode($view['publicCode'])['id'], (string) $this->seat($fx['showtimeId'], $fx['seats'][0])['hold_id']);
        // Ghế còn lại của hold cũ cũng được trả về, không chỉ ghế vừa được xin.
        $seat = $this->seat($fx['showtimeId'], $fx['seats'][1]);
        $this->assertSame('available', $seat['status']);
        $this->assertNull($seat['hold_id']);
        $this->assertNull($seat['expires_at']);
    }

    public function testExpiredOwnHoldDoesNotBlockNewHold(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $stale = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $this->forceExpired($stale['publicCode']);

        $view = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][5]]);

        $this->assertSame('created', $view['outcome']);
        $this->assertNotSame($stale['publicCode'], $view['publicCode'], 'Hold hết hạn không được hồi sinh.');
    }

    public function testCallerTransactionIsRejected(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $this->pdo->beginTransaction();
        try {
            $e = $this->rejected(fn () => $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]));
        } finally {
            $this->pdo->rollBack();
        }

        $this->assertSame(HoldException::CALLER_TRANSACTION, $e->reason());
    }

    // ==============================================================
    // replace
    // ==============================================================

    public function testReplaceSwapsSetAtomicallyWithoutExtending(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);

        $view = $this->service->replace($session, $hold['publicCode'], [$fx['seats'][2], $fx['seats'][0]]);

        $this->assertSame('replaced', $view['outcome']);
        $this->assertSame($hold['publicCode'], $view['publicCode']);
        $this->assertSame([$fx['seats'][0], $fx['seats'][2]], $view['seatIds']);
        $this->assertSame($hold['expiresAt'], $view['expiresAt'], 'Đổi tập không gia hạn.');
        $this->assertSame($hold['hardExpiresAt'], $view['hardExpiresAt']);

        $holdId = (string) $this->holdByCode($hold['publicCode'])['id'];
        $this->assertSame($holdId, (string) $this->seat($fx['showtimeId'], $fx['seats'][0])['hold_id']);
        $added = $this->seat($fx['showtimeId'], $fx['seats'][2]);
        $this->assertSame('held', $added['status']);
        $this->assertSame($holdId, (string) $added['hold_id']);
        $this->assertSame($hold['expiresAt'], $added['expires_at'], 'Ghế thêm dùng đúng hạn cũ của hold.');
        $dropped = $this->seat($fx['showtimeId'], $fx['seats'][1]);
        $this->assertSame('available', $dropped['status']);
        $this->assertNull($dropped['hold_id']);
    }

    public function testReplaceKeepsOldSetWhenNewSeatTaken(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $mine = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $theirs = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][2]]);

        $e = $this->rejected(fn () => $this->service->replace($session, $mine['publicCode'], [$fx['seats'][0], $fx['seats'][2]]));

        $this->assertSame(HoldException::SEATS_UNAVAILABLE, $e->reason());
        $this->assertSame([$fx['seats'][2]], $e->context()['seat_ids']);
        $mineId = (string) $this->holdByCode($mine['publicCode'])['id'];
        $this->assertSame($mineId, (string) $this->seat($fx['showtimeId'], $fx['seats'][0])['hold_id']);
        $this->assertSame($mineId, (string) $this->seat($fx['showtimeId'], $fx['seats'][1])['hold_id'], 'Tập cũ còn nguyên.');
        $this->assertSame(
            (string) $this->holdByCode($theirs['publicCode'])['id'],
            (string) $this->seat($fx['showtimeId'], $fx['seats'][2])['hold_id']
        );
    }

    public function testReplaceSameSetIsUnchanged(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $versionBefore = $this->seat($fx['showtimeId'], $fx['seats'][0])['version'];

        $view = $this->service->replace($session, $hold['publicCode'], [$fx['seats'][1], $fx['seats'][0]]);

        $this->assertSame('unchanged', $view['outcome']);
        $this->assertSame($hold['expiresAt'], $view['expiresAt']);
        $this->assertSame($versionBefore, $this->seat($fx['showtimeId'], $fx['seats'][0])['version'], 'Không ghi ghế khi không đổi.');
    }

    public function testReplaceRejectsEmptySet(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);

        $e = $this->rejected(fn () => $this->service->replace($session, $hold['publicCode'], []));

        $this->assertSame(HoldException::INVALID_SEATS, $e->reason());
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
    }

    public function testReplaceOnExpiredHoldReturnsExpiredAndFreesSeats(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $this->forceExpired($hold['publicCode']);

        $e = $this->rejected(fn () => $this->service->replace($session, $hold['publicCode'], [$fx['seats'][0]]));

        $this->assertSame(HoldException::HOLD_EXPIRED, $e->reason());
        // Thu hồi đã commit dù thao tác bị từ chối: hold hết hạn không giữ ghế thêm phút nào.
        $this->assertSame('expired', $this->holdByCode($hold['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][1])['status']);
    }

    /** H08: hold của session khác được đối xử như không tồn tại. */
    public function testReplaceOrReleaseOtherSessionsHoldIsNotFound(): void
    {
        $fx = $this->makeFixture();
        $theirs = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);
        $intruder = $this->makeSession();

        $replace = $this->rejected(fn () => $this->service->replace($intruder, $theirs['publicCode'], [$fx['seats'][1]]));
        $release = $this->rejected(fn () => $this->service->release($intruder, $theirs['publicCode']));

        $this->assertSame(HoldException::HOLD_NOT_FOUND, $replace->reason());
        $this->assertSame(HoldException::HOLD_NOT_FOUND, $release->reason());
        $this->assertSame('active', $this->holdByCode($theirs['publicCode'])['status']);
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][1])['status']);
    }

    /** @param string $code */
    #[DataProvider('unknownCodeProvider')]
    public function testUnknownOrMalformedCodeIsNotFound(string $code): void
    {
        $session = $this->makeSession();

        $this->assertSame(HoldException::HOLD_NOT_FOUND, $this->rejected(fn () => $this->service->replace($session, $code, [1]))->reason());
        $this->assertSame(HoldException::HOLD_NOT_FOUND, $this->rejected(fn () => $this->service->release($session, $code))->reason());
    }

    /** @return array<string,array{0:string}> */
    public static function unknownCodeProvider(): array
    {
        return [
            'well-formed but unknown' => [str_repeat('0', 48)],
            'uppercase hex' => [str_repeat('A', 48)],
            'too short' => ['abc'],
            'empty' => [''],
            'sql-ish' => ["' OR 1=1 -- " . str_repeat('a', 36)],
        ];
    }

    public function testReplaceAfterSalesCloseIsRejected(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $this->pdo->prepare('UPDATE showtimes SET sales_close_at = ? WHERE id = ?')
            ->execute([$this->at($this->dbNow()->modify('-1 second')), $fx['showtimeId']]);

        $e = $this->rejected(fn () => $this->service->replace($session, $hold['publicCode'], [$fx['seats'][1]]));

        $this->assertSame(HoldException::SHOWTIME_NOT_ON_SALE, $e->reason());
    }

    // ==============================================================
    // release
    // ==============================================================

    public function testReleaseFreesOnlyThisHoldsSeats(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $mine = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $theirs = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][2]]);

        $result = $this->service->release($session, $mine['publicCode']);

        $this->assertSame(['publicCode' => $mine['publicCode'], 'status' => 'released'], $result);
        $this->assertSame('released', $this->holdByCode($mine['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][1])['status']);
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][2])['status']);
        $this->assertSame('active', $this->holdByCode($theirs['publicCode'])['status']);
    }

    public function testReleaseTwiceIsIdempotent(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $this->service->release($session, $hold['publicCode']);
        $updatedAt = $this->holdByCode($hold['publicCode'])['updated_at'];

        $again = $this->service->release($session, $hold['publicCode']);

        $this->assertSame('released', $again['status']);
        $this->assertSame($updatedAt, $this->holdByCode($hold['publicCode'])['updated_at'], 'Lần lặp không ghi lại.');
    }

    public function testReleaseExpiredHoldReportsExpired(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $this->forceExpired($hold['publicCode']);

        $e = $this->rejected(fn () => $this->service->release($session, $hold['publicCode']));

        $this->assertSame(HoldException::HOLD_EXPIRED, $e->reason());
        $this->assertSame('expired', $this->holdByCode($hold['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
    }

    public function testReleaseWorksAfterSalesClose(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        // Đóng bán sớm hơn hạn giữ: hold vẫn active, khách vẫn phải bỏ giữ được.
        $this->pdo->prepare('UPDATE showtimes SET sales_close_at = ? WHERE id = ?')
            ->execute([$this->at($this->dbNow()->modify('-1 second')), $fx['showtimeId']]);

        $this->assertSame('released', $this->service->release($session, $hold['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
    }

    // ==============================================================
    // current
    // ==============================================================

    public function testCurrentReturnsActiveHoldOfThisSessionOnly(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][1], $fx['seats'][0]]);

        $current = $this->service->current($session, $fx['showtimeId']);

        $this->assertNotNull($current);
        $this->assertSame($hold['publicCode'], $current['publicCode']);
        $this->assertSame([$fx['seats'][0], $fx['seats'][1]], $current['seatIds']);
        $this->assertSame($hold['expiresAt'], $current['expiresAt']);
        $this->assertSame('current', $current['outcome']);
        $this->assertNull($this->service->current($this->makeSession(), $fx['showtimeId']));
    }

    public function testCurrentReturnsNullAfterExpiryWithoutWriting(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $this->forceExpired($hold['publicCode']);
        $before = $this->databaseState();

        $this->assertNull($this->service->current($session, $fx['showtimeId']));
        $this->assertSame($before, $this->databaseState(), 'current() chỉ đọc.');
    }

    public function testCurrentAfterReleaseIsNull(): void
    {
        $fx = $this->makeFixture();
        $session = $this->makeSession();
        $hold = $this->service->create($session, $fx['showtimeId'], [$fx['seats'][0]]);
        $this->service->release($session, $hold['publicCode']);

        $this->assertNull($this->service->current($session, $fx['showtimeId']));
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /** @param callable():mixed $call */
    private function rejected(callable $call): HoldException
    {
        try {
            $call();
        } catch (HoldException $e) {
            return $e;
        }
        $this->fail('Kỳ vọng HoldException.');
    }

    /**
     * Rạp + phòng 1 hàng × 10 ghế + suất (mặc định open, đang bán, chiếu sau 3 ngày) + inventory available.
     *
     * @return array{showtimeId:int,roomId:int,seats:list<int>}
     */
    private function makeFixture(string $status = 'open', string $salesOpen = '-1 hour', string $salesClose = '+1 day'): array
    {
        $tag = bin2hex(random_bytes(5));
        $this->pdo->prepare('INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([self::PREFIX . 'c-' . $tag, 'Hold Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->track('cinemas');

        $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, ?, 1, 1)'
        )->execute([$cinemaId, self::PREFIX . 'r-' . $tag, 'Room ' . $tag, self::SEATS_PER_ROOM]);
        $roomId = $this->track('rooms');

        $this->pdo->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute([self::PREFIX . 'st-' . $tag, 'Ghế hold test']);
        $seatTypeId = $this->track('seat_types');

        $seats = [];
        for ($col = 1; $col <= self::SEATS_PER_ROOM; $col++) {
            $this->pdo->prepare(
                'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
                 VALUES (?, ?, ?, ?, 1, ?, 1)'
            )->execute([$roomId, $seatTypeId, 'A' . $col, 'A', $col]);
            $seats[] = $this->track('seats');
        }

        $this->pdo->prepare('INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, ?)')
            ->execute([self::PREFIX . 'm-' . $tag, 'Phim hold ' . $tag, 'published']);
        $movieId = $this->track('movies');

        $now = $this->dbNow();
        $startsAt = $now->modify('+3 days');
        $endsAt = $startsAt->modify('+120 minutes');
        $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, 1, ?, ?, ?, ?, ?)'
        )->execute([
            $movieId,
            $roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+15 minutes')),
            $this->at($now->modify($salesOpen)),
            $this->at($now->modify($salesClose)),
            self::PREFIX . 'show-' . $tag,
            '2D',
            'vi',
            $status,
            $this->at($now),
            $this->at($now),
        ]);
        $showtimeId = $this->track('showtimes');

        $insert = $this->pdo->prepare(
            "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                    seat_type_snapshot, price_vnd, status)
             VALUES (?, ?, ?, ?, ?, 'A', ?, 1, 'Ghế hold test', 75000, 'available')"
        );
        foreach ($seats as $index => $seatId) {
            $insert->execute([$showtimeId, $seatId, $roomId, $seatTypeId, 'A' . ($index + 1), $index + 1]);
        }

        return ['showtimeId' => $showtimeId, 'roomId' => $roomId, 'seats' => $seats];
    }

    /** Guest session còn hạn; owner của hold là `user_sessions.id`. */
    private function makeSession(): int
    {
        $this->pdo->prepare(
            'INSERT INTO user_sessions (sid_hash, expires_at, created_at, updated_at)
             VALUES (?, UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([random_bytes(32)]);
        $id = (int) $this->pdo->lastInsertId();
        $this->trackSessionId($id);
        return $id;
    }

    /** Lùi hạn hold và ghế của nó về quá khứ (giữ CHECK expires_at <= hard_expires_at). */
    private function forceExpired(string $publicCode): void
    {
        $hold = $this->holdByCode($publicCode);
        $past = $this->at($this->dbNow()->modify('-1 second'));
        $this->pdo->prepare('UPDATE seat_holds SET expires_at = ? WHERE id = ?')->execute([$past, $hold['id']]);
        $this->pdo->prepare("UPDATE showtime_seats SET expires_at = ? WHERE hold_id = ? AND status = 'held'")
            ->execute([$past, $hold['id']]);
    }

    /** @return array<string,mixed> */
    private function holdByCode(string $publicCode): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM seat_holds WHERE public_code = ?');
        $statement->execute([$publicCode]);
        $row = $statement->fetch();
        $this->assertIsArray($row, "Không thấy hold {$publicCode}.");
        return $row;
    }

    /** @return array<string,mixed> */
    private function seat(int $showtimeId, int $seatId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM showtime_seats WHERE showtime_id = ? AND seat_id = ?');
        $statement->execute([$showtimeId, $seatId]);
        $row = $statement->fetch();
        $this->assertIsArray($row);
        return $row;
    }

    private function holdCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM seat_holds WHERE showtime_id = ?');
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    private function availableCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ? AND status = 'available'");
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    private function showtimeColumn(int $showtimeId, string $column): string
    {
        $statement = $this->pdo->prepare("SELECT {$column} FROM showtimes WHERE id = ?");
        $statement->execute([$showtimeId]);
        return (string) $statement->fetchColumn();
    }

    private function track(string $table): int
    {
        $id = (int) $this->pdo->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function dbNow(): DateTimeImmutable
    {
        return $this->utc((string) $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function databaseState(): array
    {
        $state = [];
        foreach (self::BASELINE_TABLES as $table => $orderBy) {
            $state[$table] = $this->pdo->query("SELECT * FROM {$table} ORDER BY {$orderBy}")->fetchAll();
        }
        return $state;
    }

    /**
     * Xóa con trước cha. Inventory và hold chỉ có thể thuộc suất do test tạo nên dọn theo showtime ID;
     * phần còn lại xóa đúng ID đã ghi, mỗi ID đúng một lần.
     */
    private function deleteOwned(): void
    {
        $showtimeIds = $this->ids['showtimes'] ?? [];
        $this->deleteWhereIn('showtime_seats', 'showtime_id', $showtimeIds, false);
        $this->deleteWhereIn('seat_holds', 'showtime_id', $showtimeIds, false);
        foreach (['showtimes', 'seats', 'seat_types', 'rooms', 'movies', 'cinemas'] as $table) {
            $this->deleteWhereIn($table, 'id', $this->ids[$table] ?? [], true);
            unset($this->ids[$table]);
        }
        $this->cleanupTracked();
    }

    /** @param list<int> $ids */
    private function deleteWhereIn(string $table, string $column, array $ids, bool $exact): void
    {
        if ($ids === []) {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare("DELETE FROM {$table} WHERE {$column} IN ({$placeholders})");
        $statement->execute(array_values($ids));
        if ($exact && $statement->rowCount() !== count($ids)) {
            throw new RuntimeException("DELETE {$table} xóa {$statement->rowCount()} row, kỳ vọng " . count($ids) . '.');
        }
    }

    private function acquireExclusiveLock(): void
    {
        $statement = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute([self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS]);
        $acquired = $statement->fetchColumn();
        if ($acquired === null || (string) $acquired !== '1') {
            $this->fail('BLOCKED: không lấy được advisory lock ' . self::LOCK_NAME . '.');
        }
        $this->lockHeld = true;
    }

    private function releaseExclusiveLock(): void
    {
        $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([self::LOCK_NAME]);
        if ((string) $statement->fetchColumn() !== '1') {
            throw new RuntimeException('RELEASE_LOCK không trả 1.');
        }
        $this->lockHeld = false;
    }
}
