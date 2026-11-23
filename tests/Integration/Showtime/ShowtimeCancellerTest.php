<?php

declare(strict_types=1);

namespace App\Tests\Integration\Showtime;

use App\Core\Database;
use App\Services\CancelShowtimeException;
use App\Services\PublishException;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimePublisher;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Integration test service-only cho ShowtimeCanceller trên MySQL thật.
 * Fixture được commit trước lời gọi service và chỉ dọn đúng ID đã ghi lại.
 *
 * @group integration
 */
final class ShowtimeCancellerTest extends TestCase
{
    private const TEST_DB = 'cinema_booking_test';
    private const PREFIX = 'cantest-';

    private PDO $pdo;
    private ShowtimeCanceller $canceller;

    /** @var array<string,list<int>> */
    private array $ids = [];

    /** @var list<string> */
    private array $createdTriggers = [];

    private ?RuntimeException $raceCleanupBlock = null;

    protected function setUp(): void
    {
        $config = $this->databaseConfig();
        $this->pdo = $this->newPdo();

        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(self::TEST_DB, $actual, "Phải chạy trên " . self::TEST_DB . ", đang ở '{$actual}'");

        $this->canceller = new ShowtimeCanceller(new Database($config, $this->pdo));
        $this->ids = [];
        $this->createdTriggers = [];
        $this->raceCleanupBlock = null;
    }

    protected function tearDown(): void
    {
        if ($this->raceCleanupBlock !== null) {
            throw new RuntimeException(
                'Cleanup blocked before transaction/DDL/DML; ' . $this->cleanupStateDescription()
                . '; race_error=' . $this->raceCleanupBlock->getMessage(),
                0,
                $this->raceCleanupBlock
            );
        }

        $transactionError = null;

        try {
            if ($this->pdo->inTransaction()) {
                if ($this->pdo->rollBack() !== true) {
                    throw new RuntimeException('Rollback cleanup returned false.');
                }
            }
            if ($this->pdo->inTransaction()) {
                throw new RuntimeException('Transaction is still active after cleanup rollback.');
            }
        } catch (Throwable $e) {
            $transactionError = $e;
        }

        if ($transactionError !== null) {
            throw new RuntimeException(
                'Cleanup aborted before DDL/DML because transaction closure was not confirmed; '
                . $this->cleanupStateDescription(),
                0,
                $transactionError
            );
        }

        $cleanupErrors = [];
        foreach ($this->createdTriggers as $index => $trigger) {
            try {
                if ($this->pdo->exec("DROP TRIGGER IF EXISTS {$trigger}") === false) {
                    throw new RuntimeException("DROP TRIGGER {$trigger} returned false.");
                }
                unset($this->createdTriggers[$index]);
            } catch (Throwable $e) {
                $cleanupErrors[] = $e;
            }
        }

        try {
            $this->dropIdsInOrder();
            $this->ids = [];
        } catch (Throwable $e) {
            $cleanupErrors[] = $e;
        }

        $this->createdTriggers = array_values($this->createdTriggers);
        if ($cleanupErrors !== []) {
            throw new RuntimeException(
                'Cleanup DDL/DML failed; ' . $this->cleanupStateDescription()
                . '; errors=' . $this->errorMessages($cleanupErrors),
                0,
                $cleanupErrors[0]
            );
        }
    }

    public function testCancelsDraftWithoutInventory(): void
    {
        $fixture = $this->makeFixture();
        $control = $this->makeFixture();
        $beforeTarget = $this->showtimeRow($fixture['showtimeId']);
        $beforeControl = $this->showtimeRow($control['showtimeId']);
        $beforeInventory = $this->inventoryRows([$fixture['showtimeId'], $control['showtimeId']]);

        $result = $this->canceller->cancel($fixture['showtimeId']);

        $this->assertSame(ShowtimeCanceller::CANCELLED, $result['outcome']);
        $this->assertSame($fixture['showtimeId'], $result['showtimeId']);
        $afterTarget = $this->showtimeRow($fixture['showtimeId']);
        $expectedTarget = $beforeTarget;
        $expectedTarget['status'] = 'cancelled';
        $expectedTarget['updated_at'] = $afterTarget['updated_at'];
        $this->assertSame($expectedTarget, $afterTarget, 'Chỉ status/updated_at của suất đích được đổi.');
        $this->assertNotSame($beforeTarget['updated_at'], $afterTarget['updated_at']);
        $this->assertSame($beforeControl, $this->showtimeRow($control['showtimeId']), 'Suất đối chứng phải giữ nguyên toàn row.');
        $this->assertSame(
            $beforeInventory,
            $this->inventoryRows([$fixture['showtimeId'], $control['showtimeId']]),
            'Hủy draft không được tạo, sửa hoặc xóa inventory.'
        );
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testCancelledReplayWritesNothingAndKeepsTimestamp(): void
    {
        $fixture = $this->makeFixture('cancelled');
        $showtimeId = $fixture['showtimeId'];
        $beforeShowtime = $this->showtimeRow($showtimeId);
        $beforeInventory = $this->inventoryRows([$showtimeId]);

        $this->createTrigger(
            'trg_cantest_replay_write',
            "CREATE TRIGGER trg_cantest_replay_write BEFORE UPDATE ON showtimes FOR EACH ROW
             BEGIN
                 IF NEW.id = {$showtimeId} THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cantest-replay-wrote';
                 END IF;
             END"
        );

        $result = $this->canceller->cancel($showtimeId);

        $this->assertSame(ShowtimeCanceller::ALREADY_CANCELLED, $result['outcome']);
        $this->assertSame($beforeShowtime, $this->showtimeRow($showtimeId));
        $this->assertSame($beforeInventory, $this->inventoryRows([$showtimeId]));
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @dataProvider inventoryStateProvider */
    public function testDraftOrCancelledWithInventoryIsInconsistent(string $status): void
    {
        $fixture = $this->makeFixture($status);
        $this->seedInventory($fixture);
        $beforeShowtime = $this->showtimeRow($fixture['showtimeId']);
        $beforeInventory = $this->inventoryRows([$fixture['showtimeId']]);

        $exception = $this->assertCancelRejected($fixture['showtimeId']);

        $this->assertSame(CancelShowtimeException::INCONSISTENT_STATE, $exception->reason());
        $this->assertSame($beforeShowtime, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeInventory, $this->inventoryRows([$fixture['showtimeId']]));
    }

    /** @return array<string,array{0:string}> */
    public static function inventoryStateProvider(): array
    {
        return ['draft' => ['draft'], 'cancelled' => ['cancelled']];
    }

    /** @dataProvider nonCancellableStatusProvider */
    public function testOpenClosedOrCompletedIsNotCancellable(string $status, bool $withInventory): void
    {
        $fixture = $this->makeFixture($status);
        if ($withInventory) {
            $this->seedInventory($fixture);
        }
        $beforeShowtime = $this->showtimeRow($fixture['showtimeId']);
        $beforeInventory = $this->inventoryRows([$fixture['showtimeId']]);

        $exception = $this->assertCancelRejected($fixture['showtimeId']);

        $this->assertSame(CancelShowtimeException::NOT_CANCELLABLE, $exception->reason());
        $this->assertSame($beforeShowtime, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeInventory, $this->inventoryRows([$fixture['showtimeId']]));
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function nonCancellableStatusProvider(): array
    {
        return [
            'open, inventory rỗng' => ['open', false],
            'open, có inventory' => ['open', true],
            'closed, inventory rỗng' => ['closed', false],
            'closed, có inventory' => ['closed', true],
            'completed, inventory rỗng' => ['completed', false],
            'completed, có inventory' => ['completed', true],
        ];
    }

    public function testRejectsInvalidIdBeforeObtainingConnection(): void
    {
        $database = new Database(null, new UnusablePdo());
        $canceller = new ShowtimeCanceller($database);

        $this->expectException(\InvalidArgumentException::class);
        $canceller->cancel(0);
    }

    public function testUnknownShowtimeDoesNotOpenTransaction(): void
    {
        $exception = $this->assertCancelRejected(PHP_INT_MAX);

        $this->assertSame(CancelShowtimeException::NOT_FOUND, $exception->reason());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testRefusesCallerTransactionAndLeavesItOpen(): void
    {
        $fixture = $this->makeFixture();
        $this->pdo->beginTransaction();

        try {
            $exception = $this->assertCancelRejected($fixture['showtimeId']);
            $this->assertSame(CancelShowtimeException::CALLER_TRANSACTION, $exception->reason());
            $this->assertTrue($this->pdo->inTransaction());
            $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testPersistenceFailureRollsBackAndKeepsOriginalPdoException(): void
    {
        $fixture = $this->makeFixture();
        $this->installFailUpdateTrigger($fixture['showtimeId']);

        try {
            $this->canceller->cancel($fixture['showtimeId']);
            $this->fail('Trigger phải làm UPDATE ném PDOException.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('cantest-update-failure', $e->getMessage());
        }

        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
        $this->assertSame(0, $this->inventoryCount($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testConditionalUpdateAffectingNoRowRollsBack(): void
    {
        $fixture = $this->makeFixture();
        $showtimeId = $fixture['showtimeId'];
        $this->createTrigger(
            'trg_cantest_neutralize_update',
            "CREATE TRIGGER trg_cantest_neutralize_update BEFORE UPDATE ON showtimes FOR EACH ROW
             BEGIN
                 IF NEW.id = {$showtimeId} AND NEW.status = 'cancelled' THEN
                     SET NEW.status = OLD.status;
                     SET NEW.updated_at = OLD.updated_at;
                 END IF;
             END"
        );

        $exception = $this->assertCancelRejected($showtimeId);

        $this->assertSame(CancelShowtimeException::INCONSISTENT_STATE, $exception->reason());
        $this->assertSame('draft', $this->statusOf($showtimeId));
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testWrittenCommitThatLosesAcknowledgementIsUnknown(): void
    {
        $fixture = $this->makeFixture();
        $pdo = $this->newAckLosingPdo();
        $canceller = new ShowtimeCanceller(new Database($this->databaseConfig(), $pdo));

        try {
            $canceller->cancel($fixture['showtimeId']);
            $this->fail('Commit mất ACK phải ném exception.');
        } catch (CancelShowtimeException $e) {
            $this->assertSame(CancelShowtimeException::COMMIT_OUTCOME_UNKNOWN, $e->reason());
            $this->assertTrue($e->context()['has_writes']);
        }

        $this->assertTrue($pdo->realCommitSucceeded);
        $this->assertSame(1, $pdo->commitAttempts);
        $this->assertSame('cancelled', $this->statusOf($fixture['showtimeId']));
    }

    public function testReplayCommitThatLosesAcknowledgementReportsCloseFailure(): void
    {
        $fixture = $this->makeFixture('cancelled');
        $beforeShowtime = $this->showtimeRow($fixture['showtimeId']);
        $beforeInventory = $this->inventoryRows([$fixture['showtimeId']]);
        $pdo = $this->newAckLosingPdo();
        $canceller = new ShowtimeCanceller(new Database($this->databaseConfig(), $pdo));

        try {
            $canceller->cancel($fixture['showtimeId']);
            $this->fail('Commit replay mất ACK phải ném exception.');
        } catch (CancelShowtimeException $e) {
            $this->assertSame(CancelShowtimeException::TRANSACTION_CLOSE_FAILED, $e->reason());
            $this->assertFalse($e->context()['has_writes']);
            $this->assertTrue($e->context()['data_unchanged']);
        }

        $this->assertTrue($pdo->realCommitSucceeded);
        $this->assertSame($beforeShowtime, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeInventory, $this->inventoryRows([$fixture['showtimeId']]));
    }

    public function testCommitReturningFalseIsNotTreatedAsAcknowledged(): void
    {
        $fixture = $this->makeFixture();
        $pdo = $this->newCommitFalsePdo();
        $canceller = new ShowtimeCanceller(new Database($this->databaseConfig(), $pdo));

        $exception = $this->captureCancelException($canceller, $fixture['showtimeId']);

        $this->assertSame(CancelShowtimeException::COMMIT_OUTCOME_UNKNOWN, $exception->reason());
        $this->assertTrue($pdo->realCommitSucceeded);
        $this->assertSame('cancelled', $this->statusOf($fixture['showtimeId']));
    }

    /** @dataProvider rollbackFailureModeProvider */
    public function testRollbackFailureIsDistinctAndKeepsBothErrors(string $mode): void
    {
        $fixture = $this->makeFixture();
        $this->installFailUpdateTrigger($fixture['showtimeId']);
        $pdo = $mode === 'throw' ? $this->newRollbackLosingAckPdo() : $this->newRollbackFalsePdo();
        $canceller = new ShowtimeCanceller(new Database($this->databaseConfig(), $pdo));

        $exception = $this->captureCancelException($canceller, $fixture['showtimeId']);

        $this->assertSame(CancelShowtimeException::ROLLBACK_FAILED, $exception->reason());
        $this->assertTrue($exception->context()['dml_attempted']);
        $this->assertStringContainsString('cantest-update-failure', $exception->context()['original_error']);
        $this->assertInstanceOf(PDOException::class, $exception->getPrevious());
        $this->assertSame('draft', $this->statusOf($fixture['showtimeId']));
    }

    /** @return array<string,array{0:string}> */
    public static function rollbackFailureModeProvider(): array
    {
        return ['throws' => ['throw'], 'returns false' => ['false']];
    }

    public function testRollbackFailureBeforeAnyDmlRecordsThatNothingWasAttempted(): void
    {
        $fixture = $this->makeFixture('open');
        $pdo = $this->newRollbackLosingAckPdo();
        $canceller = new ShowtimeCanceller(new Database($this->databaseConfig(), $pdo));

        $exception = $this->captureCancelException($canceller, $fixture['showtimeId']);

        $this->assertSame(CancelShowtimeException::ROLLBACK_FAILED, $exception->reason());
        $this->assertFalse($exception->context()['dml_attempted']);
        $this->assertStringContainsString('chỉ draft mới được hủy', $exception->context()['original_error']);
        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));
    }

    public function testCancelPublishRaceUsesSameRoomRecordLock(): void
    {
        $fixture = $this->makeFixture('draft', 2, true);

        $race = $this->runCancelPublishRace($fixture['showtimeId'], $fixture['roomId']);

        $this->assertTrue($race['both_waited_for_room'], 'Hai worker phải chờ đúng record khóa phòng trước khi nhả mutex.');
        $byRole = [];
        foreach ($race['outcomes'] as $outcome) {
            $byRole[$outcome['role']] = $outcome;
        }

        if (($byRole['cancel']['outcome'] ?? null) === ShowtimeCanceller::CANCELLED) {
            $this->assertSame('exception', $byRole['publish']['outcome'] ?? null);
            $this->assertSame(PublishException::INCONSISTENT_STATE, $byRole['publish']['reason'] ?? null);
            $this->assertSame('cancelled', $this->statusOf($fixture['showtimeId']));
            $this->assertSame(0, $this->inventoryCount($fixture['showtimeId']));
            return;
        }

        $this->assertSame(ShowtimePublisher::CREATED, $byRole['publish']['outcome'] ?? null);
        $this->assertSame('exception', $byRole['cancel']['outcome'] ?? null);
        $this->assertSame(CancelShowtimeException::NOT_CANCELLABLE, $byRole['cancel']['reason'] ?? null);
        $this->assertSame('open', $this->statusOf($fixture['showtimeId']));

        $inventory = $this->inventoryRows([$fixture['showtimeId']]);
        $expectedInventory = [];
        foreach ($fixture['seatIds'] as $index => $seatId) {
            $row = [
                'showtime_id' => $fixture['showtimeId'],
                'seat_id' => $seatId,
                'room_id' => $fixture['roomId'],
                'seat_type_id' => $fixture['seatTypeId'],
                'seat_code_snapshot' => 'C1-' . ($index + 1),
                'row_label_snapshot' => 'A',
                'col_index_snapshot' => $index + 1,
                'row_index_snapshot' => 1,
                'seat_type_snapshot' => 'Ghế canceller',
                'price_vnd' => 75000,
                'status' => 'available',
                'hold_id' => null,
                'booking_id' => null,
                'expires_at' => null,
                'version' => 1,
                'created_at' => $inventory[$index]['created_at'] ?? null,
                'updated_at' => $inventory[$index]['updated_at'] ?? null,
            ];
            $this->assertNotNull($row['created_at'], 'Publisher phải chốt created_at cho inventory.');
            $this->assertSame($row['created_at'], $row['updated_at']);
            $expectedInventory[] = $row;
        }
        $this->assertSame($expectedInventory, $inventory, 'Publisher thắng phải snapshot đúng toàn row cho mọi seat ID fixture.');
    }

    /** @return array{cinemaId:int,roomId:int,movieId:int,seatTypeId:int,showtimeId:int,seatIds:list<int>} */
    private function makeFixture(string $status = 'draft', int $seatCount = 1, bool $withPrice = false): array
    {
        $tag = bin2hex(random_bytes(5));
        $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute([self::PREFIX . 'c-' . $tag, 'Canceller Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->track('cinemas');

        $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, ?, 1, 1)'
        )->execute([$cinemaId, self::PREFIX . 'r-' . $tag, 'Room ' . $tag, $seatCount]);
        $roomId = $this->track('rooms');

        $this->pdo->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute([self::PREFIX . 'st-' . $tag, 'Ghế canceller']);
        $seatTypeId = $this->track('seat_types');

        $seatIds = [];
        for ($column = 1; $column <= $seatCount; $column++) {
            $this->pdo->prepare(
                'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
                 VALUES (?, ?, ?, ?, 1, ?, 1)'
            )->execute([$roomId, $seatTypeId, "C1-{$column}", 'A', $column]);
            $seatIds[] = $this->track('seats');
        }

        $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, ?)'
        )->execute([self::PREFIX . 'm-' . $tag, 'Phim canceller ' . $tag, 'published']);
        $movieId = $this->track('movies');

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $startsAt = $now->modify('+24 hours');
        $endsAt = $startsAt->modify('+2 hours');
        $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 30, 1, ?, ?, ?, ?, ?)'
        )->execute([
            $movieId,
            $roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+30 minutes')),
            $this->at($now->modify('-1 hour')),
            $this->at($startsAt->modify('-30 minutes')),
            self::PREFIX . 'show-' . $tag,
            '2D',
            'vi',
            $status,
            '2026-01-01 00:00:00.000001',
            '2026-01-01 00:00:00.000002',
        ]);
        $showtimeId = $this->track('showtimes');

        if ($withPrice) {
            $this->pdo->prepare(
                'INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
                 VALUES (?, ?, ?, 75000, 0, 1)'
            )->execute([$cinemaId, $seatTypeId, '2D']);
            $this->track('price_rules');
        }

        return compact('cinemaId', 'roomId', 'movieId', 'seatTypeId', 'showtimeId', 'seatIds');
    }

    /** @param array{roomId:int,seatTypeId:int,showtimeId:int,seatIds:list<int>} $fixture */
    private function seedInventory(array $fixture): void
    {
        $this->pdo->prepare(
            "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                    seat_type_snapshot, price_vnd, status)
             VALUES (?, ?, ?, ?, 'C1-1', 'A', 1, 1, 'Ghế canceller', 75000, 'available')"
        )->execute([
            $fixture['showtimeId'],
            $fixture['seatIds'][0],
            $fixture['roomId'],
            $fixture['seatTypeId'],
        ]);
    }

    private function installFailUpdateTrigger(int $showtimeId): void
    {
        $this->createTrigger(
            'trg_cantest_fail_update',
            "CREATE TRIGGER trg_cantest_fail_update BEFORE UPDATE ON showtimes FOR EACH ROW
             BEGIN
                 IF NEW.id = {$showtimeId} AND NEW.status = 'cancelled' THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cantest-update-failure';
                 END IF;
             END"
        );
    }

    /**
     * @return array{both_waited_for_room:bool,outcomes:list<array<string,mixed>>}
     */
    private function runCancelPublishRace(int $showtimeId, int $roomId): array
    {
        $config = $this->databaseConfig();
        $dsn = $this->dsn($config);
        $script = dirname(__DIR__, 2) . '/Support/showtime_cancel_publish_worker.php';
        $tmpDir = sys_get_temp_dir() . '/cantest-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);

        $barrierFile = $tmpDir . '/barrier';
        $procs = [];
        $resultFiles = [];
        $coordinatorCommitted = false;
        $result = null;
        $primaryError = null;

        try {
            $this->pdo->beginTransaction();
            $statement = $this->pdo->prepare('SELECT id FROM rooms WHERE id = ? FOR UPDATE');
            $statement->execute([$roomId]);
            $coordinatorConnectionId = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

            foreach (['cancel', 'publish'] as $index => $role) {
                $readyFile = $tmpDir . '/ready_' . $index . '.json';
                $resultFile = $tmpDir . '/result_' . $index . '.json';
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $script, $dsn, (string) $config['user'], (string) $showtimeId, $role, $barrierFile, $readyFile, $resultFile],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'HOME' => getenv('HOME') ?: '/tmp',
                        'CINEMA_DB_PASSWORD' => (string) $config['password'],
                    ]
                );
                $this->assertIsResource($proc, "Không fork được worker {$role}");
                $pid = null;
                $procs[] = compact('proc', 'pipes', 'readyFile', 'role', 'pid');
                $procIndex = array_key_last($procs);
                $spawnStatus = proc_get_status($proc);
                if (is_array($spawnStatus) && isset($spawnStatus['pid'])) {
                    $procs[$procIndex]['pid'] = (int) $spawnStatus['pid'];
                }
                $resultFiles[] = $resultFile;
            }

            $ready = $this->waitForReadyWorkers($procs);
            file_put_contents($barrierFile, 'go');

            $bothWaited = $this->waitForRoomRecordWaits(
                array_column($ready, 'connection_id'),
                $coordinatorConnectionId,
                $roomId
            );
            $this->assertTrue(
                $bothWaited,
                'Chưa thấy cả hai worker chờ đúng PRIMARY record của rooms; không được nhả khóa rồi suy diễn race.'
            );

            $this->assertTrue($this->pdo->commit());
            $coordinatorCommitted = true;

            $result = [
                'both_waited_for_room' => $bothWaited,
                'outcomes' => $this->collectWorkers($procs, $resultFiles),
            ];
        } catch (Throwable $e) {
            $primaryError = $e;
        }

        $cleanupErrors = [];
        $stopResult = $this->stopWorkersBeforeRoomUnlock($procs);
        $cleanupErrors = array_merge($cleanupErrors, $stopResult['errors']);

        if (!$coordinatorCommitted) {
            if ($stopResult['all_exited']) {
                try {
                    if ($this->pdo->inTransaction() && $this->pdo->rollBack() !== true) {
                        throw new RuntimeException('Coordinator rollback returned false.');
                    }
                    if ($this->pdo->inTransaction()) {
                        throw new RuntimeException('Coordinator transaction is still active after rollback.');
                    }
                } catch (Throwable $e) {
                    $cleanupErrors[] = $e;
                }
            } else {
                $cleanupErrors[] = new RuntimeException(
                    'Coordinator rollback was skipped because worker exit was not confirmed.'
                );
            }
        }

        $statesByRole = [];
        foreach ($stopResult['workers'] as $workerState) {
            $statesByRole[$workerState['role']] = $workerState;
        }
        foreach ($procs as $entry) {
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe) && !fclose($pipe)) {
                    $cleanupErrors[] = new RuntimeException("Could not close {$entry['role']} worker pipe.");
                }
            }

            $workerState = $statesByRole[$entry['role']] ?? [
                'role' => (string) $entry['role'],
                'pid' => $entry['pid'],
                'state' => 'unknown',
                'error' => 'Worker state was absent from termination result.',
            ];
            if ($workerState['state'] !== 'exited') {
                $cleanupErrors[] = new RuntimeException(
                    "Worker process resource retained: {$this->workerStateDescription($workerState)}."
                );
            } else {
                try {
                    proc_close($entry['proc']);
                } catch (Throwable $e) {
                    $cleanupErrors[] = new RuntimeException(
                        "Could not close {$entry['role']} worker process resource.",
                        0,
                        $e
                    );
                }
            }
        }

        if ($stopResult['all_exited']) {
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                if (!unlink($file)) {
                    $cleanupErrors[] = new RuntimeException("Could not remove race temp file {$file}.");
                }
            }
            if (is_dir($tmpDir) && !rmdir($tmpDir)) {
                $cleanupErrors[] = new RuntimeException("Could not remove race temp directory {$tmpDir}.");
            }
        } else {
            $cleanupErrors[] = new RuntimeException("Race temp directory retained: {$tmpDir}.");
            $primaryMessage = $primaryError === null ? 'none' : $primaryError::class . ': ' . $primaryError->getMessage();
            $this->raceCleanupBlock = new RuntimeException(
                'Worker exit not confirmed; workers=' . json_encode($stopResult['workers'], JSON_THROW_ON_ERROR)
                . '; primary_error=' . $primaryMessage
                . '; cleanup_errors=' . $this->errorMessages($cleanupErrors)
                . '; ' . $this->cleanupStateDescription(),
                0,
                $primaryError ?? $cleanupErrors[0]
            );
        }

        if ($this->raceCleanupBlock !== null) {
            throw $this->raceCleanupBlock;
        }

        if ($cleanupErrors !== []) {
            $primaryMessage = $primaryError === null ? '' : '; primary_error=' . $primaryError->getMessage();
            throw new RuntimeException(
                'Race cleanup failed' . $primaryMessage . '; cleanup_errors=' . $this->errorMessages($cleanupErrors),
                0,
                $primaryError ?? $cleanupErrors[0]
            );
        }
        if ($primaryError !== null) {
            throw $primaryError;
        }
        if (!is_array($result)) {
            throw new RuntimeException('Race completed without a result.');
        }

        return $result;
    }

    /**
     * @param list<array<string,mixed>> $procs
     * @return array{
     *     all_exited:bool,
     *     workers:list<array{role:string,pid:?int,state:string,error:?string}>,
     *     errors:list<Throwable>
     * }
     */
    private function stopWorkersBeforeRoomUnlock(array $procs): array
    {
        $errors = [];
        foreach ($procs as $entry) {
            $workerState = $this->workerState($entry);
            if ($workerState['state'] !== 'exited') {
                try {
                    if (!proc_terminate($entry['proc'])) {
                        throw new RuntimeException('proc_terminate returned false.');
                    }
                } catch (Throwable $e) {
                    $errors[] = new RuntimeException(
                        "Termination request failed: {$this->workerStateDescription($workerState)}.",
                        0,
                        $e
                    );
                }
            }
        }

        $workerStates = $this->waitForWorkerExit($procs, microtime(true) + 10.0);
        if (!$this->allWorkersExited($workerStates)) {
            $statesByRole = [];
            foreach ($workerStates as $workerState) {
                $statesByRole[$workerState['role']] = $workerState;
            }
            foreach ($procs as $entry) {
                $workerState = $statesByRole[$entry['role']] ?? $this->workerState($entry);
                if ($workerState['state'] !== 'exited') {
                    try {
                        if (!proc_terminate($entry['proc'], 9)) {
                            throw new RuntimeException('proc_terminate(SIGKILL) returned false.');
                        }
                    } catch (Throwable $e) {
                        $errors[] = new RuntimeException(
                            "Forced termination request failed: {$this->workerStateDescription($workerState)}.",
                            0,
                            $e
                        );
                    }
                }
            }
            $workerStates = $this->waitForWorkerExit($procs, microtime(true) + 5.0);
        }

        $allExited = $this->allWorkersExited($workerStates);
        foreach ($workerStates as $workerState) {
            if ($workerState['error'] !== null) {
                $errors[] = new RuntimeException(
                    "Worker state observation failed: {$this->workerStateDescription($workerState)}."
                );
            }
        }
        if (!$allExited) {
            $errors[] = new RuntimeException(
                'Workers did not reach confirmed exited state by termination deadline: '
                . implode(', ', array_map(
                    fn (array $workerState): string => $this->workerStateDescription($workerState),
                    $workerStates
                ))
            );
        }

        return [
            'all_exited' => $allExited,
            'workers' => $workerStates,
            'errors' => $errors,
        ];
    }

    /**
     * @param list<array<string,mixed>> $procs
     * @return list<array{role:string,pid:?int,state:string,error:?string}>
     */
    private function waitForWorkerExit(array $procs, float $deadline): array
    {
        do {
            $workerStates = array_map(
                fn (array $entry): array => $this->workerState($entry),
                $procs
            );
            if ($this->allWorkersExited($workerStates)) {
                return $workerStates;
            }
            if (microtime(true) >= $deadline) {
                return $workerStates;
            }
            usleep(2000);
        } while (true);
    }

    /** @param array<string,mixed> $entry @return array{role:string,pid:?int,state:string,error:?string} */
    private function workerState(array $entry): array
    {
        try {
            $status = proc_get_status($entry['proc']);
        } catch (Throwable $e) {
            return [
                'role' => (string) $entry['role'],
                'pid' => $entry['pid'],
                'state' => 'unknown',
                'error' => $e::class . ': ' . $e->getMessage(),
            ];
        }
        if (!is_array($status) || !array_key_exists('running', $status)) {
            return [
                'role' => (string) $entry['role'],
                'pid' => $entry['pid'],
                'state' => 'unknown',
                'error' => 'proc_get_status returned an unusable value.',
            ];
        }

        $pid = isset($status['pid']) ? (int) $status['pid'] : $entry['pid'];
        return [
            'role' => (string) $entry['role'],
            'pid' => $pid,
            'state' => $status['running'] ? 'running' : 'exited',
            'error' => null,
        ];
    }

    /** @param list<array{role:string,pid:?int,state:string,error:?string}> $workerStates */
    private function allWorkersExited(array $workerStates): bool
    {
        foreach ($workerStates as $workerState) {
            if ($workerState['state'] !== 'exited') {
                return false;
            }
        }
        return true;
    }

    /** @param array{role:string,pid:?int,state:string,error:?string} $workerState */
    private function workerStateDescription(array $workerState): string
    {
        $pid = $workerState['pid'] === null ? 'unknown' : (string) $workerState['pid'];
        $error = $workerState['error'] === null ? '' : ",observation_error={$workerState['error']}";
        return "role={$workerState['role']},pid={$pid},state={$workerState['state']}{$error}";
    }

    private function createTrigger(string $name, string $sql): void
    {
        if ($this->pdo->exec($sql) === false) {
            throw new RuntimeException("CREATE TRIGGER {$name} returned false.");
        }
        $this->createdTriggers[] = $name;
    }

    private function cleanupStateDescription(): string
    {
        return 'tracked_ids=' . json_encode($this->ids, JSON_THROW_ON_ERROR)
            . '; created_triggers=' . json_encode(array_values($this->createdTriggers), JSON_THROW_ON_ERROR);
    }

    /** @param list<Throwable> $errors */
    private function errorMessages(array $errors): string
    {
        return implode(' | ', array_map(
            static fn (Throwable $error): string => $error::class . ': ' . $error->getMessage(),
            $errors
        ));
    }

    /** @param list<array<string,mixed>> $procs @return list<array{role:string,connection_id:int}> */
    private function waitForReadyWorkers(array $procs): array
    {
        $deadline = microtime(true) + 30.0;
        while (true) {
            $ready = [];
            foreach ($procs as $entry) {
                $raw = is_file($entry['readyFile']) ? file_get_contents($entry['readyFile']) : '';
                $decoded = json_decode((string) $raw, true);
                if (!is_array($decoded)) {
                    $ready = [];
                    break;
                }
                $ready[] = ['role' => (string) $decoded['role'], 'connection_id' => (int) $decoded['connection_id']];
            }
            if (count($ready) === count($procs)) {
                return $ready;
            }
            if (microtime(true) > $deadline) {
                $this->fail('Barrier timeout: không đủ worker báo connection id.');
            }
            usleep(2000);
        }
    }

    /** @param list<int> $workerConnectionIds */
    private function waitForRoomRecordWaits(
        array $workerConnectionIds,
        int $coordinatorConnectionId,
        int $roomId
    ): bool {
        $sql = "SELECT COUNT(DISTINCT requester_thread.PROCESSLIST_ID)
                FROM performance_schema.data_lock_waits waits
                JOIN performance_schema.data_locks requested
                  ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                JOIN performance_schema.threads requester_thread
                  ON requester_thread.THREAD_ID = requested.THREAD_ID
                JOIN performance_schema.data_locks blocking
                  ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
                JOIN performance_schema.threads blocker_thread
                  ON blocker_thread.THREAD_ID = blocking.THREAD_ID
                WHERE requested.OBJECT_SCHEMA = DATABASE()
                  AND requested.OBJECT_NAME = 'rooms'
                  AND requested.INDEX_NAME = 'PRIMARY'
                  AND requested.LOCK_TYPE = 'RECORD'
                  AND requested.LOCK_DATA = ?
                  AND requester_thread.PROCESSLIST_ID IN (?, ?)
                  AND blocker_thread.PROCESSLIST_ID = ?";
        $statement = $this->pdo->prepare($sql);
        $deadline = microtime(true) + 15.0;

        while (true) {
            $statement->execute([
                (string) $roomId,
                $workerConnectionIds[0],
                $workerConnectionIds[1],
                $coordinatorConnectionId,
            ]);
            if ((int) $statement->fetchColumn() === 2) {
                return true;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(2000);
        }
    }

    /** @param list<array<string,mixed>> $procs @param list<string> $resultFiles @return list<array<string,mixed>> */
    private function collectWorkers(array $procs, array $resultFiles): array
    {
        $deadline = microtime(true) + 60.0;
        foreach ($procs as $entry) {
            while (proc_get_status($entry['proc'])['running']) {
                if (microtime(true) > $deadline) {
                    $this->fail('Worker timeout.');
                }
                usleep(2000);
            }
        }

        $outcomes = [];
        foreach ($resultFiles as $resultFile) {
            $decoded = json_decode((string) file_get_contents($resultFile), true);
            $this->assertIsArray($decoded, 'Worker phải ghi JSON hợp lệ.');
            $outcomes[] = $decoded;
        }
        return $outcomes;
    }

    private function assertCancelRejected(int $showtimeId): CancelShowtimeException
    {
        return $this->captureCancelException($this->canceller, $showtimeId);
    }

    private function captureCancelException(
        ShowtimeCanceller $canceller,
        int $showtimeId
    ): CancelShowtimeException {
        try {
            $canceller->cancel($showtimeId);
        } catch (CancelShowtimeException $e) {
            return $e;
        }
        $this->fail("cancel({$showtimeId}) phải bị từ chối.");
    }

    private function newAckLosingPdo(): CancellerCommitSucceedsThenLosesAckPdo
    {
        $config = $this->databaseConfig();
        return new CancellerCommitSucceedsThenLosesAckPdo(
            $this->dsn($config),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    private function newCommitFalsePdo(): CancellerCommitSucceedsThenReturnsFalsePdo
    {
        $config = $this->databaseConfig();
        return new CancellerCommitSucceedsThenReturnsFalsePdo(
            $this->dsn($config),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    private function newRollbackLosingAckPdo(): CancellerRollbackSucceedsThenLosesAckPdo
    {
        $config = $this->databaseConfig();
        return new CancellerRollbackSucceedsThenLosesAckPdo(
            $this->dsn($config),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    private function newRollbackFalsePdo(): CancellerRollbackSucceedsThenReturnsFalsePdo
    {
        $config = $this->databaseConfig();
        return new CancellerRollbackSucceedsThenReturnsFalsePdo(
            $this->dsn($config),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    /** @return array<string,mixed> */
    private function databaseConfig(): array
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = self::TEST_DB;
        return $config;
    }

    private function newPdo(): PDO
    {
        $config = $this->databaseConfig();
        return new PDO(
            $this->dsn($config),
            (string) $config['user'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    /** @param array<string,mixed> $config */
    private function dsn(array $config): string
    {
        return sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) $config['host'],
            (int) $config['port'],
            self::TEST_DB
        );
    }

    private function track(string $table): int
    {
        $id = (int) $this->pdo->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function statusOf(int $showtimeId): string
    {
        $statement = $this->pdo->prepare('SELECT status FROM showtimes WHERE id = ?');
        $statement->execute([$showtimeId]);
        return (string) $statement->fetchColumn();
    }

    private function inventoryCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ?');
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function showtimeRow(int $showtimeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, movie_id, room_id, starts_at, ends_at, occupied_until,
                    sales_open_at, sales_close_at, movie_title_snapshot,
                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                    format, language, status, created_at, updated_at
             FROM showtimes
             WHERE id = ?'
        );
        $statement->execute([$showtimeId]);
        $row = $statement->fetch();
        $this->assertIsArray($row, "Showtime {$showtimeId} phải tồn tại để snapshot.");

        foreach (['id', 'movie_id', 'room_id', 'duration_minutes_snapshot', 'cleanup_minutes', 'layout_version'] as $column) {
            $row[$column] = (int) $row[$column];
        }

        return $row;
    }

    /** @param list<int> $showtimeIds @return list<array<string,mixed>> */
    private function inventoryRows(array $showtimeIds): array
    {
        if ($showtimeIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($showtimeIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot,
                    row_index_snapshot, seat_type_snapshot, price_vnd, status,
                    hold_id, booking_id, expires_at, version, created_at, updated_at
             FROM showtime_seats
             WHERE showtime_id IN ({$placeholders})
             ORDER BY showtime_id ASC, seat_id ASC"
        );
        $statement->execute($showtimeIds);
        $rows = $statement->fetchAll();

        foreach ($rows as &$row) {
            foreach (
                [
                    'showtime_id', 'seat_id', 'room_id', 'seat_type_id',
                    'col_index_snapshot', 'price_vnd', 'version',
                ] as $column
            ) {
                $row[$column] = (int) $row[$column];
            }
            $row['row_index_snapshot'] = $row['row_index_snapshot'] === null
                ? null
                : (int) $row['row_index_snapshot'];
            $row['hold_id'] = $row['hold_id'] === null ? null : (int) $row['hold_id'];
            $row['booking_id'] = $row['booking_id'] === null ? null : (int) $row['booking_id'];
        }
        unset($row);

        return $rows;
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }

    private function dropIdsInOrder(): void
    {
        $showtimeIds = $this->ids['showtimes'] ?? [];
        if ($showtimeIds !== []) {
            $in = implode(', ', array_map('intval', $showtimeIds));
            $this->pdo->exec("DELETE FROM showtime_seats WHERE showtime_id IN ({$in})");
        }

        foreach (['price_rules', 'showtimes', 'seats', 'seat_types', 'rooms', 'movies', 'cinemas'] as $table) {
            $ids = $this->ids[$table] ?? [];
            if ($ids !== []) {
                $in = implode(', ', array_map('intval', $ids));
                $this->pdo->exec("DELETE FROM {$table} WHERE id IN ({$in})");
            }
        }
    }
}

final class UnusablePdo extends PDO
{
    public function __construct()
    {
    }
}

final class CancellerCommitSucceedsThenLosesAckPdo extends PDO
{
    public bool $realCommitSucceeded = false;
    public int $commitAttempts = 0;

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        $this->commitAttempts++;
        parent::commit();
        $this->realCommitSucceeded = true;
        throw new PDOException('simulated lost commit acknowledgement');
    }
}

final class CancellerCommitSucceedsThenReturnsFalsePdo extends PDO
{
    public bool $realCommitSucceeded = false;

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        parent::commit();
        $this->realCommitSucceeded = true;
        return false;
    }
}

final class CancellerRollbackSucceedsThenLosesAckPdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function rollBack(): bool
    {
        parent::rollBack();
        throw new PDOException('simulated lost rollback acknowledgement');
    }
}

final class CancellerRollbackSucceedsThenReturnsFalsePdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function rollBack(): bool
    {
        parent::rollBack();
        return false;
    }
}
