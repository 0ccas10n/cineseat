<?php

declare(strict_types=1);

namespace App\Tests\Integration\Booking;

use App\Core\Database;
use App\Legacy\Models\Concession;
use PHPUnit\Framework\TestCase;

/**
 * Concession chỉ có SELECT (không ghi) nên dùng fixture đã commit + dọn theo ID tracked,
 * khuôn `BookingServiceTest` — không cần transaction rollback riêng như `BookingModelTest`.
 *
 * @group integration
 */
final class ConcessionModelTest extends TestCase
{
    use BookingFixtureTrait;

    private Concession $concessions;

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->concessions = new Concession(new Database(null, $this->pdo));
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHoldFixture('ConcessionModelTest');
    }

    public function testFindActiveOrderedExcludesInactiveAndSortsByName(): void
    {
        $this->seedConcession(['name' => 'Bắp phô mai', 'is_active' => 1]);
        $this->seedConcession(['name' => 'Ắp caramel', 'is_active' => 1]);
        $this->seedConcession(['name' => 'Ngừng bán', 'is_active' => 0]);

        $rows = $this->concessions->findActiveOrdered();

        $this->assertCount(2, $rows);
        $this->assertSame('Ắp caramel', $rows[0]['name']);
        $this->assertSame('Bắp phô mai', $rows[1]['name']);
    }

    public function testLockByIdsReturnsRowsRegardlessOfActiveStatus(): void
    {
        $activeId = $this->seedConcession(['is_active' => 1]);
        $inactiveId = $this->seedConcession(['is_active' => 0]);
        $missingId = $activeId + $inactiveId + 999999;

        $rows = $this->concessions->lockByIds([$activeId, $inactiveId, $missingId]);

        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['id']] = $row;
        }
        $this->assertCount(2, $rows);
        $this->assertTrue($byId[$activeId]['isActive']);
        $this->assertFalse($byId[$inactiveId]['isActive']);
        $this->assertArrayNotHasKey($missingId, $byId);
    }

    public function testLockByIdsWithEmptyListDoesNotQuery(): void
    {
        $this->assertSame([], $this->concessions->lockByIds([]));
    }
}
