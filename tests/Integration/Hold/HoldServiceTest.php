<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Services\HoldException;
use App\Services\HoldService;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Integration test cho HoldService trên MySQL verify cô lập, một connection (Task 2–3
 * của docs/plans/2026-11-03-hold-service.md). Fixture và cleanup: HoldFixtureTrait.
 *
 * @group integration
 */
final class HoldServiceTest extends TestCase
{
    use HoldFixtureTrait;

    private HoldService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('HoldServiceTest');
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
}
