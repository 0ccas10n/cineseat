<?php

declare(strict_types=1);

namespace App\Tests\Integration\Hold;

use App\Services\HoldService;
use App\Tests\Support\ArtisanProcessTrait;
use App\Tests\Support\ForeignCandidateGuard;
use App\Tests\Support\KilledArtisanTrait;
use App\Tests\Support\LaravelConnection;
use PHPUnit\Framework\TestCase;

/**
 * Lệnh `cinema:expire-holds` (Task 5, ca H06/H07): chạy thật như process riêng trên
 * verify DB. DB là nguồn sự thật nên chạy lại sau restart vẫn đúng và không làm gì thêm.
 *
 * @group integration
 */
final class ExpireHoldsCliTest extends TestCase
{
    use HoldFixtureTrait;
    use ArtisanProcessTrait;
    use ForeignCandidateGuard;
    use KilledArtisanTrait;

    private HoldService $service;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->service = new HoldService(LaravelConnection::on($this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('ExpireHoldsCliTest');
    }

    /** H07: hold quá hạn được thu hồi; chạy lại (như sau restart) không làm gì thêm. */
    public function testCliExpiresDueHoldsAndIsIdempotent(): void
    {
        $fx = $this->makeFixture();
        $other = $this->makeFixture();
        $dueA = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $dueB = $this->service->create($this->makeSession(), $other['showtimeId'], [$other['seats'][0]]);
        $live = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][5]]);
        $this->forceExpired($dueA['publicCode']);
        $this->forceExpired($dueB['publicCode']);

        $first = $this->runCli();

        $this->assertSame(0, $first['exit'], $first['stderr']);
        $this->assertStringContainsString('expired_holds=2 showtimes=2', $first['stdout']);
        $this->assertSame('expired', $this->holdByCode($dueA['publicCode'])['status']);
        $this->assertSame('expired', $this->holdByCode($dueB['publicCode'])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);
        $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][1])['status']);
        $this->assertSame('available', $this->seat($other['showtimeId'], $other['seats'][0])['status']);
        $this->assertSame('active', $this->holdByCode($live['publicCode'])['status'], 'Hold còn hạn không bị đụng.');
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][5])['status']);

        $before = $this->databaseState();
        $second = $this->runCli();

        $this->assertSame(0, $second['exit'], $second['stderr']);
        $this->assertStringContainsString('expired_holds=0 showtimes=0', $second['stdout']);
        $this->assertSame($before, $this->databaseState(), 'Lần chạy lại không ghi gì.');
    }

    /**
     * H07 (M8a): lệnh bị SIGKILL sau khi đã thả ghế, trước khi đổi hold. Transaction chưa commit nên hold và
     * ghế giữ nguyên; chạy lại (như sau restart) thu hồi đúng một lần.
     */
    public function testKilledMidTransactionLeavesHoldIntactAndRestartExpiresOnce(): void
    {
        $fx = $this->makeFixture();
        $due = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0], $fx['seats'][1]]);
        $this->forceExpired($due['publicCode']);
        $hold = $this->holdByCode($due['publicCode']);
        $before = $this->databaseState();

        try {
            $this->createSleepTrigger('seat_holds', (int) $hold['id'], 'expired');
            $this->assertNoForeignCandidate();
            $this->killArtisanInsideTransaction(['cinema:expire-holds']);
        } finally {
            $this->dropSleepTrigger();
        }

        $this->assertSame($before, $this->databaseState(), 'Transaction bị giết không được để lại ghi nào.');
        $this->assertSame('held', $this->seat($fx['showtimeId'], $fx['seats'][0])['status']);

        $restart = $this->runCli();

        $this->assertSame(0, $restart['exit'], $restart['stderr']);
        $this->assertStringContainsString('expired_holds=1 showtimes=1', $restart['stdout']);
        $this->assertSame('expired', $this->holdByCode($due['publicCode'])['status']);
        foreach ([0, 1] as $index) {
            $this->assertSame('available', $this->seat($fx['showtimeId'], $fx['seats'][$index])['status']);
        }
        $again = $this->runCli();
        $this->assertStringContainsString('expired_holds=0 showtimes=0', $again['stdout']);
    }

    /** H06: request của B đã thu hồi và giữ lại ghế của hold A quá hạn; lần dọn sau không được thả ghế của B. */
    public function testStaleExpiryDoesNotFreeSeatOfNewHold(): void
    {
        $fx = $this->makeFixture();
        $stale = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);
        $this->forceExpired($stale['publicCode']);
        $fresh = $this->service->create($this->makeSession(), $fx['showtimeId'], [$fx['seats'][0]]);

        $run = $this->runCli();

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertStringContainsString('expired_holds=0', $run['stdout']);
        $this->assertSame('expired', $this->holdByCode($stale['publicCode'])['status']);
        $this->assertSame('active', $this->holdByCode($fresh['publicCode'])['status']);
        $seat = $this->seat($fx['showtimeId'], $fx['seats'][0]);
        $this->assertSame('held', $seat['status']);
        $this->assertSame((string) $this->holdByCode($fresh['publicCode'])['id'], (string) $seat['hold_id']);
    }

    public function testRejectsUnknownOption(): void
    {
        $before = $this->databaseState();
        $run = $this->runCli(['--foo']);

        $this->assertSame(1, $run['exit']);
        $this->assertStringContainsString('--foo', $run['stdout'] . $run['stderr']);
        $this->assertSame($before, $this->databaseState(), 'Option lạ không được chạm DB.');
    }

    /** @param list<string> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('badLimitProvider')]
    public function testCliRejectsBadLimit(string $arg): void
    {
        $run = $this->runCli([$arg]);

        $this->assertSame(2, $run['exit']);
        $this->assertSame('', $run['stdout']);
    }

    /** @return array<string,array{0:string}> */
    public static function badLimitProvider(): array
    {
        return [
            'zero' => ['--limit=0'],
            'too large' => ['--limit=1001'],
            'not a number' => ['--limit=abc'],
            'leading zero' => ['--limit=05'],
        ];
    }

    /**
     * Chạy lệnh artisan như process riêng, cùng env verify của container.
     *
     * @param list<string> $args
     * @return array{exit:int|null,stdout:string,stderr:string}
     */
    private function runCli(array $args = []): array
    {
        $this->assertNoForeignCandidate();

        return $this->runArtisan(['cinema:expire-holds', ...$args]);
    }
}
