<?php

declare(strict_types=1);

namespace App\Tests\Integration\Showtime;

use App\Tests\Support\TestDatabase as Database;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimePublisher;
use App\Services\ShowtimeUpdater;
use App\Services\UpdateShowtimeException;
use App\Tests\Support\LaravelConnection;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Integration test service-only cho ShowtimeUpdater trên MySQL verify cô lập.
 * Fixture được commit trước lời gọi service; cleanup chỉ xóa đúng ID test đã ghi lại
 * và so toàn bộ dữ liệu inventory/hold/booking/giá với trạng thái trước test.
 *
 * @group integration
 */
final class ShowtimeUpdaterTest extends TestCase
{
    use AuthFixtureTrait;

    private const PREFIX = 'updtest-';

    /** Bảng Updater tuyệt đối không được ghi; snapshot toàn row, sắp theo PK. */
    private const PROTECTED_TABLES = [
        'showtime_seats' => 'showtime_id, seat_id',
        'seat_holds' => 'id',
        'bookings' => 'id',
        'booking_items' => 'id',
        'price_rules' => 'id',
    ];

    /** Bảng nghiệp vụ còn lại so toàn row trước/sau test; khóa sắp xếp là PK. */
    private const BASELINE_TABLES = [
        'cinemas' => 'id',
        'rooms' => 'id',
        'seat_types' => 'id',
        'seats' => 'id',
        'movies' => 'id',
        'showtimes' => 'id',
    ];

    /**
     * Advisory lock dùng chung cho mọi test fixture-DML trên verify DB này. Chỉ loại trừ
     * lẫn nhau giữa các test cùng protocol; không chặn writer không gọi GET_LOCK.
     */
    private const LOCK_NAME = 'cinema_booking_test:fixture-dml';
    private const LOCK_TIMEOUT_SECONDS = 10;
    private const TEST_SCHEMA = 'cinema_booking_test';

    private PDO $pdo;
    private ShowtimeUpdater $updater;
    /** @var array<string,list<int>> */
    private array $ids = [];
    /**
     * Trạng thái trigger theo tên: 'unconfirmed' (chưa có bằng chứng CREATE thành công),
     * 'owned' (CREATE thành công + catalog khớp fingerprint), 'removed' (catalog xác nhận không còn).
     * Có mặt trong map KHÔNG phải bằng chứng ownership; chỉ 'owned' mới được DROP.
     *
     * @var array<string,array{state:string,body:string}>
     */
    private array $ownedTriggers = [];
    /** @var list<string> Lỗi cleanup ghi lại để không che lỗi gốc của test. */
    private array $cleanupErrors = [];
    /** Khác null ⇒ không còn an toàn để chạy DDL/DML cleanup trên connection này. */
    private ?string $cleanupBlocked = null;
    /** @var array<string,mixed> */
    private array $baseline = [];
    private bool $lockHeld = false;
    private bool $identityVerified = false;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        $this->pdo = $this->authPdo();
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // Lock giữ trên CHÍNH connection làm fixture DML/DDL và cleanup, tới cuối tearDown.
        $this->acquireExclusiveLock();
        $this->assertNoForeignActiveSessions();
        $this->updater = new ShowtimeUpdater(LaravelConnection::on($this->pdo));
        // Baseline chụp sau khi có lock và trước mọi fixture DML.
        $this->baseline = $this->databaseState();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->lockHeld) {
            return;
        }

        $errors = [];
        // Transaction chưa đóng chắc chắn thì DDL (commit ngầm) và DELETE đều không an toàn: chặn mọi bước sau.
        if ($this->cleanupBlocked === null) {
            try {
                if ($this->pdo->inTransaction() && $this->pdo->rollBack() !== true) {
                    throw new RuntimeException('rollBack() trả về false.');
                }
                if ($this->pdo->inTransaction()) {
                    throw new RuntimeException('Transaction vẫn mở sau rollBack().');
                }
            } catch (Throwable $e) {
                $this->cleanupBlocked = 'rollback: ' . get_class($e) . ': ' . $e->getMessage();
            }
        }

        if ($this->cleanupBlocked === null) {
            // Fallback: test dùng trigger đã tự dọn trong finally; ở đây chỉ còn trigger chưa dọn được.
            $this->dropOwnedTriggers();
            if ($this->identityVerified) {
                try {
                    $this->deleteOwned();
                    $this->assertSame($this->baseline, $this->databaseState(), 'Cleanup phải trả DB về đúng trạng thái trước test.');
                } catch (Throwable $e) {
                    $errors[] = get_class($e) . ': ' . $e->getMessage();
                }
            }
        } else {
            $errors[] = 'BLOCKED: ' . $this->cleanupBlocked . ' (đã bỏ qua DROP TRIGGER, DELETE fixture và baseline)';
        }

        // Mọi trigger chưa 'removed' (kể cả 'unconfirmed') đều chặn việc nhả lock.
        $residualTriggers = array_keys(array_filter(
            $this->ownedTriggers,
            static fn (array $trigger): bool => $trigger['state'] !== 'removed'
        ));
        // Gộp lỗi trước khi quyết định nhả lock: mọi cleanup error (DELETE, baseline, trigger, session) đều chặn release.
        $errors = array_merge($this->cleanupErrors, $errors);
        if ($this->cleanupBlocked === null && $residualTriggers === [] && $errors === []) {
            try {
                $this->releaseExclusiveLock();
            } catch (Throwable $e) {
                $errors[] = 'release lock: ' . get_class($e) . ': ' . $e->getMessage();
            }
        } else {
            // Khi cleanup lỗi, không chủ động nhả advisory lock và tearDown báo thất bại. Lock chỉ còn hiệu lực
            // khi session sở hữu còn sống; điều này không chứng minh DB sạch hoặc runner khác tiếp tục bị cô lập
            // sau khi session đóng.
            $errors[] = 'Giữ advisory lock tới khi connection đóng vì cleanup chưa xác nhận sạch; trigger còn lại: '
                . ($residualTriggers === [] ? '(không)' : implode(', ', $residualTriggers));
        }

        if ($errors !== []) {
            $message = 'Cleanup chưa hoàn tất: ' . implode(' | ', $errors);
            // Lỗi của test có thể che lỗi tearDown trong báo cáo PHPUnit, nên ghi log thêm.
            error_log('[ShowtimeUpdaterTest] ' . $message);
            $this->fail($message);
        }
    }

    // ==============================================================
    // Happy path
    // ==============================================================

    public function testUpdatesSixFieldsAndRecomputesDerivedColumns(): void
    {
        $fixture = $this->makeFixture();
        $control = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $beforeControl = $this->showtimeRow($control['showtimeId']);
        $beforeProtected = $this->protectedRows();

        $startsUtc = $fixture['now']->modify('+5 days')->setTime(13, 15, 30, 123456);
        $local = new DateTimeZone('+07:00');
        $result = $this->update($this->args($fixture, [
            'startsAt' => $startsUtc->setTimezone($local),
            'salesOpenAt' => $startsUtc->modify('-1 day')->setTimezone($local),
            'salesCloseAt' => $startsUtc->modify('-30 minutes')->setTimezone($local),
            'format' => 'IMAX',
            'language' => 'en',
            'cleanupMinutes' => 45,
        ]));

        $after = $this->showtimeRow($fixture['showtimeId']);
        $expected = array_merge($before, [
            'starts_at' => $this->at($startsUtc),
            'ends_at' => $this->at($startsUtc->modify('+120 minutes')),
            'occupied_until' => $this->at($startsUtc->modify('+165 minutes')),
            'sales_open_at' => $this->at($startsUtc->modify('-1 day')),
            'sales_close_at' => $this->at($startsUtc->modify('-30 minutes')),
            'format' => 'IMAX',
            'language' => 'en',
            'cleanup_minutes' => 45,
            'updated_at' => $after['updated_at'],
        ]);
        $this->assertSame($expected, $after, 'Chỉ sáu trường lịch, hai cột dẫn xuất và updated_at được đổi.');
        $this->assertSame(ShowtimeUpdater::UPDATED, $result['outcome']);
        $this->assertSame($fixture['showtimeId'], $result['showtimeId']);
        $this->assertSame($after['updated_at'], $result['updatedAt']);
        $this->assertTrue($after['updated_at'] > $before['updated_at'], 'Token mới phải tiến lên.');
        $this->assertSame($beforeControl, $this->showtimeRow($control['showtimeId']));
        $this->assertSame($beforeProtected, $this->protectedRows());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testCrossMidnightScheduleRollsDerivedColumnsToNextDay(): void
    {
        $fixture = $this->makeFixture();
        $startsUtc = $fixture['now']->modify('+5 days')->setTime(23, 10);
        $nextDay = $startsUtc->modify('+1 day')->format('Y-m-d');

        $this->update($this->args($fixture, [
            'startsAt' => $startsUtc,
            'salesOpenAt' => $startsUtc->modify('-1 day'),
            'salesCloseAt' => $startsUtc->modify('-1 hour'),
            'cleanupMinutes' => 30,
        ]));

        $row = $this->showtimeRow($fixture['showtimeId']);
        $this->assertSame($this->at($startsUtc), $row['starts_at']);
        $this->assertSame($nextDay . ' 01:10:00.000000', $row['ends_at']);
        $this->assertSame($nextDay . ' 01:40:00.000000', $row['occupied_until']);
    }

    public function testNoOpWritesNothingAndKeepsToken(): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $beforeProtected = $this->protectedRows();
        $utc = new DateTimeZone('UTC');

        $result = $this->update($this->args($fixture, [
            // Cùng thời điểm, khác offset: vẫn là no-op sau khi chuẩn hoá UTC.
            'startsAt' => (new DateTimeImmutable($before['starts_at'], $utc))->setTimezone(new DateTimeZone('-05:00')),
            'salesOpenAt' => new DateTimeImmutable($before['sales_open_at'], $utc),
            'salesCloseAt' => new DateTimeImmutable($before['sales_close_at'], $utc),
            'format' => $before['format'],
            'language' => $before['language'],
            'cleanupMinutes' => $before['cleanup_minutes'],
        ]));

        $this->assertSame(ShowtimeUpdater::UNCHANGED, $result['outcome']);
        $this->assertSame($fixture['token'], $result['updatedAt']);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']), 'No-op không được ghi, kể cả updated_at.');
        $this->assertSame($beforeProtected, $this->protectedRows());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testNewTokenAdvancesEvenWhenStoredTokenIsAheadOfDbClock(): void
    {
        $fixture = $this->makeFixture('draft', false, '2099-01-01 00:00:00.000000');

        $result = $this->update($this->args($fixture));

        $this->assertSame('2099-01-01 00:00:00.000001', $result['updatedAt']);
        $this->assertSame('2099-01-01 00:00:00.000001', $this->showtimeRow($fixture['showtimeId'])['updated_at']);
    }

    public function testOwnCurrentWindowIsNotCountedAsOverlap(): void
    {
        $fixture = $this->makeFixture();
        $startsAt = $fixture['startsAt']->modify('+10 minutes');

        $result = $this->update($this->args($fixture, [
            'startsAt' => $startsAt,
            'salesOpenAt' => $startsAt->modify('-2 days'),
            'salesCloseAt' => $startsAt->modify('-1 hour'),
        ]));

        $this->assertSame(ShowtimeUpdater::UPDATED, $result['outcome']);
        $this->assertSame($this->at($startsAt), $this->showtimeRow($fixture['showtimeId'])['starts_at']);
    }

    public function testAdjacentWindowIsAllowed(): void
    {
        $fixture = $this->makeFixture();
        $otherStart = $fixture['now']->modify('+6 days');
        $this->insertShowtime($fixture['roomId'], $fixture['movieId'], $otherStart, 'draft', $fixture['token']);
        // 120 phút chiếu + 15 phút dọn ⇒ occupied_until chạm đúng starts_at của suất kia.
        $startsAt = $otherStart->modify('-135 minutes');

        $result = $this->update($this->args($fixture, [
            'startsAt' => $startsAt,
            'salesOpenAt' => $startsAt->modify('-2 days'),
            'salesCloseAt' => $startsAt->modify('-1 hour'),
            'cleanupMinutes' => 15,
        ]));

        $this->assertSame(ShowtimeUpdater::UPDATED, $result['outcome']);
        $this->assertSame($this->at($otherStart), $this->showtimeRow($fixture['showtimeId'])['occupied_until']);
    }

    // ==============================================================
    // Optimistic concurrency
    // ==============================================================

    public function testStaleTokenIsRejectedWithoutWriting(): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);

        $exception = $this->rejected($this->args($fixture, ['expectedUpdatedAt' => '2000-01-01 00:00:00.000000']));

        $this->assertSame(UpdateShowtimeException::STALE, $exception->reason());
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testSecondUpdateWithSameTokenIsStale(): void
    {
        $fixture = $this->makeFixture();
        $this->update($this->args($fixture));
        $afterFirst = $this->showtimeRow($fixture['showtimeId']);
        $startsAt = $fixture['now']->modify('+7 days');

        $exception = $this->rejected($this->args($fixture, [
            'startsAt' => $startsAt,
            'salesOpenAt' => $startsAt->modify('-2 days'),
            'salesCloseAt' => $startsAt->modify('-1 hour'),
        ]));

        $this->assertSame(UpdateShowtimeException::STALE, $exception->reason());
        $this->assertSame($afterFirst, $this->showtimeRow($fixture['showtimeId']), 'Request thua phải không ghi đè request thắng.');
    }

    public function testConditionalUpdateAffectingNoRowIsNotTreatedAsNoOp(): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $showtimeId = $fixture['showtimeId'];
        // Trigger giữ nguyên mọi cột ⇒ UPDATE khớp dòng nhưng ảnh hưởng 0 dòng.
        $this->createOwnedTrigger(
            "BEGIN
                 IF NEW.id = {$showtimeId} THEN
                     SET NEW.starts_at = OLD.starts_at, NEW.ends_at = OLD.ends_at,
                         NEW.occupied_until = OLD.occupied_until, NEW.sales_open_at = OLD.sales_open_at,
                         NEW.sales_close_at = OLD.sales_close_at, NEW.format = OLD.format,
                         NEW.language = OLD.language, NEW.cleanup_minutes = OLD.cleanup_minutes,
                         NEW.updated_at = OLD.updated_at;
                 END IF;
             END"
        );

        try {
            $exception = $this->rejected($this->args($fixture));

            $this->assertSame(UpdateShowtimeException::INCONSISTENT_STATE, $exception->reason());
            $this->assertSame(0, $exception->context()['affected']);
            $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
            $this->assertFalse($this->pdo->inTransaction());
        } finally {
            $this->dropOwnedTriggers();
        }
    }

    // ==============================================================
    // State / dependents
    // ==============================================================

    /** @dataProvider nonDraftStatusProvider */
    public function testOnlyDraftIsEditable(string $status): void
    {
        $fixture = $this->makeFixture($status);
        $before = $this->showtimeRow($fixture['showtimeId']);

        $exception = $this->rejected($this->args($fixture));

        $this->assertSame(UpdateShowtimeException::NOT_EDITABLE, $exception->reason());
        $this->assertSame($status, $exception->context()['status']);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @return array<string,array{0:string}> */
    public static function nonDraftStatusProvider(): array
    {
        return [
            'open' => ['open'],
            'closed' => ['closed'],
            'completed' => ['completed'],
            'cancelled' => ['cancelled'],
        ];
    }

    /** @dataProvider dependentProvider */
    public function testDraftWithDependentRowsIsInconsistent(string $kind, string $contextKey): void
    {
        $fixture = $this->makeFixture();
        $this->seedDependent($fixture, $kind);
        $before = $this->showtimeRow($fixture['showtimeId']);
        $beforeProtected = $this->protectedRows();

        $exception = $this->rejected($this->args($fixture));

        $this->assertSame(UpdateShowtimeException::INCONSISTENT_STATE, $exception->reason());
        $this->assertSame(1, $exception->context()[$contextKey]);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeProtected, $this->protectedRows());
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function dependentProvider(): array
    {
        return [
            'inventory' => ['inventory', 'inventory'],
            'seat hold' => ['hold', 'holds'],
            'booking' => ['booking', 'bookings'],
        ];
    }

    public function testUnknownShowtimeIsNotFoundWithoutTransaction(): void
    {
        $fixture = $this->makeFixture();

        $exception = $this->rejected($this->args($fixture, ['showtimeId' => PHP_INT_MAX]));

        $this->assertSame(UpdateShowtimeException::NOT_FOUND, $exception->reason());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testNonPositiveIdIsInvalidArgument(): void
    {
        $fixture = $this->makeFixture();

        $this->expectException(InvalidArgumentException::class);
        $this->update($this->args($fixture, ['showtimeId' => 0]));
    }

    public function testRefusesCallerTransactionAndLeavesItOpen(): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $this->pdo->beginTransaction();

        try {
            $exception = $this->rejected($this->args($fixture));
            $this->assertSame(UpdateShowtimeException::CALLER_TRANSACTION, $exception->reason());
            $this->assertTrue($this->pdo->inTransaction());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
    }

    // ==============================================================
    // Validation
    // ==============================================================

    /** @dataProvider invalidInputProvider */
    public function testInvalidInputIsRejectedBeforeTransaction(array $overrides): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);

        $exception = $this->rejected($this->args($fixture, $overrides));

        $this->assertSame(UpdateShowtimeException::INVALID_INPUT, $exception->reason());
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidInputProvider(): array
    {
        return [
            'cleanup negative' => [['cleanupMinutes' => -1]],
            'cleanup over column' => [['cleanupMinutes' => 65536]],
            'empty format' => [['format' => '']],
            'format over column' => [['format' => str_repeat('F', 21)]],
            'empty language' => [['language' => '']],
            'multibyte language over column' => [['language' => str_repeat('ễ', 21)]],
            'token without fraction' => [['expectedUpdatedAt' => '2026-01-01 00:00:00']],
            'token in RFC 3339 form' => [['expectedUpdatedAt' => '2026-01-01T00:00:00.000000Z']],
            'token impossible date' => [['expectedUpdatedAt' => '2026-02-30 00:00:00.000000']],
            'token trailing LF' => [['expectedUpdatedAt' => "2026-01-01 00:00:00.000000\n"]],
        ];
    }

    /** @dataProvider invalidScheduleProvider */
    public function testInvalidScheduleIsRejected(string $case, string $reason): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $now = $fixture['now'];
        $startsAt = $now->modify('+4 days');
        $overrides = match ($case) {
            'starts in past' => [
                'startsAt' => $now->modify('-1 hour'),
                'salesOpenAt' => $now->modify('-3 hours'),
                'salesCloseAt' => $now->modify('-2 hours'),
            ],
            'sales open equals close' => [
                'salesOpenAt' => $startsAt->modify('-1 hour'),
                'salesCloseAt' => $startsAt->modify('-1 hour'),
            ],
            'sales close after starts' => ['salesCloseAt' => $startsAt->modify('+1 minute')],
        };

        $exception = $this->rejected($this->args($fixture, $overrides));

        $this->assertSame($reason, $exception->reason());
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function invalidScheduleProvider(): array
    {
        return [
            'starts in past' => ['starts in past', UpdateShowtimeException::STARTS_IN_PAST],
            'sales open equals close' => ['sales open equals close', UpdateShowtimeException::INVALID_TIME_WINDOW],
            'sales close after starts' => ['sales close after starts', UpdateShowtimeException::INVALID_TIME_WINDOW],
        ];
    }

    /** @dataProvider unusableSourceProvider */
    public function testUnusableSourceIsRejected(string $table, string $column, string $value, string $reason): void
    {
        $fixture = $this->makeFixture();
        $id = match ($table) {
            'movies' => $fixture['movieId'],
            'rooms' => $fixture['roomId'],
            'cinemas' => $fixture['cinemaId'],
        };
        // Chỉ sửa row fixture của chính test, theo PK.
        $this->pdo->prepare("UPDATE {$table} SET {$column} = ? WHERE id = ?")->execute([$value, $id]);
        $before = $this->showtimeRow($fixture['showtimeId']);

        $exception = $this->rejected($this->args($fixture));

        $this->assertSame($reason, $exception->reason());
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @return array<string,array{0:string,1:string,2:string,3:string}> */
    public static function unusableSourceProvider(): array
    {
        return [
            'movie archived' => ['movies', 'status', 'archived', UpdateShowtimeException::MOVIE_NOT_PUBLISHED],
            'room inactive' => ['rooms', 'is_active', '0', UpdateShowtimeException::ROOM_INACTIVE],
            'cinema inactive' => ['cinemas', 'is_active', '0', UpdateShowtimeException::CINEMA_INACTIVE],
        ];
    }

    public function testOverlapWithAnotherShowtimeIsRoomBusy(): void
    {
        $fixture = $this->makeFixture();
        $otherStart = $fixture['now']->modify('+6 days');
        $otherId = $this->insertShowtime($fixture['roomId'], $fixture['movieId'], $otherStart, 'draft', $fixture['token']);
        $before = $this->showtimeRow($fixture['showtimeId']);
        $startsAt = $otherStart->modify('-60 minutes');

        $exception = $this->rejected($this->args($fixture, [
            'startsAt' => $startsAt,
            'salesOpenAt' => $startsAt->modify('-2 days'),
            'salesCloseAt' => $startsAt->modify('-1 hour'),
        ]));

        $this->assertSame(UpdateShowtimeException::ROOM_BUSY, $exception->reason());
        $this->assertSame([$otherId], $exception->context()['conflicting_showtime_ids']);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
    }

    // ==============================================================
    // Transaction failure paths
    // ==============================================================

    public function testPersistenceFailureRollsBackAndKeepsOriginalPdoException(): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $this->installFailUpdateTrigger($fixture['showtimeId']);

        try {
            try {
                $this->update($this->args($fixture));
                $this->fail('Trigger phải làm UPDATE ném PDOException.');
            } catch (PDOException $e) {
                $this->assertStringContainsString('updtest-update-failure', $e->getMessage());
            }

            $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
            $this->assertFalse($this->pdo->inTransaction());
        } finally {
            $this->dropOwnedTriggers();
        }
    }

    public function testWrittenCommitThatLosesAcknowledgementIsUnknown(): void
    {
        $fixture = $this->makeFixture();
        $pdo = $this->newConnection(UpdaterCommitSucceedsThenLosesAckPdo::class);
        $args = $this->args($fixture);

        $exception = $this->withCoordinatorLock(
            fn (): UpdateShowtimeException => $this->rejected($args, new ShowtimeUpdater(LaravelConnection::on($pdo)))
        );

        $this->assertSame(UpdateShowtimeException::COMMIT_OUTCOME_UNKNOWN, $exception->reason());
        $this->assertTrue($exception->context()['has_writes']);
        $this->assertSame(1, $pdo->commitAttempts);
        $this->assertTrue($pdo->realCommitSucceeded);
        $this->assertSame($this->at($args['startsAt']), $this->showtimeRow($fixture['showtimeId'])['starts_at']);
    }

    public function testNoOpCommitThatLosesAcknowledgementReportsCloseFailure(): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $utc = new DateTimeZone('UTC');
        $pdo = $this->newConnection(UpdaterCommitSucceedsThenLosesAckPdo::class);

        $args = $this->args($fixture, [
            'startsAt' => new DateTimeImmutable($before['starts_at'], $utc),
            'salesOpenAt' => new DateTimeImmutable($before['sales_open_at'], $utc),
            'salesCloseAt' => new DateTimeImmutable($before['sales_close_at'], $utc),
        ]);

        $exception = $this->withCoordinatorLock(
            fn (): UpdateShowtimeException => $this->rejected($args, new ShowtimeUpdater(LaravelConnection::on($pdo)))
        );

        $this->assertSame(UpdateShowtimeException::TRANSACTION_CLOSE_FAILED, $exception->reason());
        $this->assertFalse($exception->context()['has_writes']);
        $this->assertTrue($exception->context()['data_unchanged']);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testRollbackFailureIsDistinctAndKeepsOriginalError(): void
    {
        $fixture = $this->makeFixture();
        $pdo = $this->newConnection(UpdaterRollbackSucceedsThenLosesAckPdo::class);

        $exception = $this->withCoordinatorLock(
            fn (): UpdateShowtimeException => $this->rejected(
                $this->args($fixture, ['expectedUpdatedAt' => '2000-01-01 00:00:00.000000']),
                new ShowtimeUpdater(LaravelConnection::on($pdo))
            )
        );

        $this->assertSame(UpdateShowtimeException::ROLLBACK_FAILED, $exception->reason());
        $this->assertFalse($exception->context()['dml_attempted']);
        $this->assertStringContainsString('sau lần đọc', $exception->context()['original_error']);
    }

    // ==============================================================
    // Tương tác Publish / Cancel (tuần tự) và khóa phòng
    // ==============================================================

    public function testUpdateAfterPublishIsNotEditableAndInventoryUntouched(): void
    {
        $fixture = $this->makeFixture('draft', true);
        $published = (new ShowtimePublisher(LaravelConnection::on($this->pdo)))->publish($fixture['showtimeId']);
        $this->assertSame(ShowtimePublisher::CREATED, $published['outcome']);
        $before = $this->showtimeRow($fixture['showtimeId']);
        $beforeProtected = $this->protectedRows();

        $exception = $this->rejected($this->args($fixture, ['expectedUpdatedAt' => $before['updated_at']]));

        $this->assertSame(UpdateShowtimeException::NOT_EDITABLE, $exception->reason());
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeProtected, $this->protectedRows());
    }

    public function testPublishAfterUpdateUsesNewSchedule(): void
    {
        $fixture = $this->makeFixture('draft', true);
        $args = $this->args($fixture);
        $this->update($args);

        $published = (new ShowtimePublisher(LaravelConnection::on($this->pdo)))->publish($fixture['showtimeId']);

        $this->assertSame(ShowtimePublisher::CREATED, $published['outcome']);
        $this->assertSame(1, $published['totalSeats']);
        $row = $this->showtimeRow($fixture['showtimeId']);
        $this->assertSame('open', $row['status']);
        $this->assertSame($this->at($args['startsAt']), $row['starts_at']);
        $this->assertSame(1, $this->inventoryCount($fixture['showtimeId']));
    }

    public function testUpdateAfterCancelIsNotEditable(): void
    {
        $fixture = $this->makeFixture();
        (new ShowtimeCanceller(LaravelConnection::on($this->pdo)))->cancel($fixture['showtimeId']);
        $before = $this->showtimeRow($fixture['showtimeId']);

        $exception = $this->rejected($this->args($fixture, ['expectedUpdatedAt' => $before['updated_at']]));

        $this->assertSame(UpdateShowtimeException::NOT_EDITABLE, $exception->reason());
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testCancelAfterUpdateSeesUpdatedDraft(): void
    {
        $fixture = $this->makeFixture();
        $args = $this->args($fixture);
        $this->update($args);

        $cancelled = (new ShowtimeCanceller(LaravelConnection::on($this->pdo)))->cancel($fixture['showtimeId']);

        $this->assertSame(ShowtimeCanceller::CANCELLED, $cancelled['outcome']);
        $row = $this->showtimeRow($fixture['showtimeId']);
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame($this->at($args['startsAt']), $row['starts_at']);
        $this->assertSame(0, $this->inventoryCount($fixture['showtimeId']));
    }

    /**
     * Publish/Cancel giữ khóa phòng suốt transaction; Updater phải xếp hàng sau
     * đúng khóa đó. Đây là kiểm chứng một tiến trình, không phải race hai worker.
     */
    public function testUpdateWaitsForRoomLockHeldByAnotherTransaction(): void
    {
        $fixture = $this->makeFixture();
        $before = $this->showtimeRow($fixture['showtimeId']);
        $observer = $this->newConnection(PDO::class);
        $previousTimeout = (int) $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();

        try {
            if ($observer->beginTransaction() !== true) {
                throw new RuntimeException('Observer không mở được transaction.');
            }
            $observer->prepare('SELECT id FROM rooms WHERE id = ? FOR UPDATE')->execute([$fixture['roomId']]);
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $this->update($this->args($fixture));
                $this->fail('Updater phải chờ khóa phòng do transaction khác giữ.');
            } catch (PDOException $e) {
                $this->assertSame(1205, (int) ($e->errorInfo[1] ?? 0), 'Phải là lock wait timeout.');
            }
        } finally {
            $this->restoreLockWaitTimeout($previousTimeout);
            $this->releaseObserver($observer);
        }

        // Observer chưa chắc đã nhả khóa phòng thì mọi assertion/cleanup sau đều dựa trên giả định sai.
        if ($this->cleanupBlocked !== null) {
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    // ==============================================================
    // Race hai tiến trình (M8a, TASKS 5.4)
    // ==============================================================

    /** @return array<string,array{list<string>}> thứ tự worker xếp hàng sau khóa phòng */
    public static function updatePublishOrderProvider(): array
    {
        return [
            'update xếp hàng trước' => [['update', 'publish']],
            'publish xếp hàng trước' => [['publish', 'update']],
        ];
    }

    /**
     * @dataProvider updatePublishOrderProvider
     * @param list<string> $order
     */
    public function testUpdatePublishRaceEndsOpenWithExactlyOneSchedule(array $order): void
    {
        $fixture = $this->makeFixture('draft', true);
        $args = $this->args($fixture);
        $before = $this->showtimeRow($fixture['showtimeId']);
        // Giá ưu tiên hơn chỉ hiệu lực quanh giờ chiếu mới: ghế phải mang giá của đúng lịch được publish.
        $this->pdo->prepare(
            'INSERT INTO price_rules (cinema_id, seat_type_id, format, valid_from, price_vnd, priority, is_active)
             VALUES (?, ?, ?, ?, 90000, 1, 1)'
        )->execute([$fixture['cinemaId'], $fixture['seatTypeId'], '2D', $this->at($args['startsAt']->modify('-12 hours'))]);
        $this->track('price_rules');

        $byRole = $this->byRole($this->runRoomLockRace(
            $fixture,
            array_map(static fn (string $role): array => [$role, $role === 'update' ? $args : null], $order)
        ));

        $row = $this->showtimeRow($fixture['showtimeId']);
        $price = $this->pdo->prepare('SELECT price_vnd FROM showtime_seats WHERE showtime_id = ?');
        $price->execute([$fixture['showtimeId']]);
        $this->assertSame(
            ($byRole['update']['outcome'] ?? null) === ShowtimeUpdater::UPDATED ? 90000 : 75000,
            (int) $price->fetchColumn(),
            'Giá ghế phải theo lịch đã publish.'
        );
        $this->assertSame(ShowtimePublisher::CREATED, $byRole['publish']['outcome'] ?? null);
        $this->assertSame('open', $row['status']);
        $this->assertSame(1, $this->inventoryCount($fixture['showtimeId']), 'Publish thắng hay thua lượt vẫn phải đủ ghế.');
        if (($byRole['update']['outcome'] ?? null) === ShowtimeUpdater::UPDATED) {
            $this->assertSchedule($args, $row);
        } else {
            $this->assertRejected(UpdateShowtimeException::NOT_EDITABLE, $byRole['update'] ?? []);
            $this->assertSame($before['starts_at'], $row['starts_at']);
            $this->assertSame($before['sales_close_at'], $row['sales_close_at']);
        }
    }

    /**
     * @dataProvider updateCancelOrderProvider
     * @param list<string> $order
     */
    public function testUpdateCancelRaceAlwaysCancelsWithoutInventory(array $order): void
    {
        $fixture = $this->makeFixture('draft', true);
        $args = $this->args($fixture);
        $before = $this->showtimeRow($fixture['showtimeId']);

        $byRole = $this->byRole($this->runRoomLockRace(
            $fixture,
            array_map(static fn (string $role): array => [$role, $role === 'update' ? $args : null], $order)
        ));

        $row = $this->showtimeRow($fixture['showtimeId']);
        $this->assertSame(ShowtimeCanceller::CANCELLED, $byRole['cancel']['outcome'] ?? null);
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame(0, $this->inventoryCount($fixture['showtimeId']));
        if (($byRole['update']['outcome'] ?? null) === ShowtimeUpdater::UPDATED) {
            $this->assertSchedule($args, $row);
        } else {
            $this->assertRejected(UpdateShowtimeException::NOT_EDITABLE, $byRole['update'] ?? []);
            $this->assertSame($before['starts_at'], $row['starts_at']);
        }
    }

    /** @return array<string,array{list<string>}> */
    public static function updateCancelOrderProvider(): array
    {
        return [
            'update xếp hàng trước' => [['update', 'cancel']],
            'cancel xếp hàng trước' => [['cancel', 'update']],
        ];
    }

    /** Giới hạn 4.3 mục 2: hai người sửa cùng token thì đúng một người thắng, không trộn trường. */
    public function testTwoUpdatesWithSameTokenLetExactlyOneWin(): void
    {
        $fixture = $this->makeFixture();
        $other = $fixture['now']->modify('+6 days');
        $candidates = [
            $this->args($fixture),
            $this->args($fixture, [
                'startsAt' => $other,
                'salesOpenAt' => $other->modify('-3 days'),
                'salesCloseAt' => $other->modify('-2 hours'),
                'format' => '3D',
                'language' => 'en',
                'cleanupMinutes' => 20,
            ]),
        ];

        $outcomes = $this->runRoomLockRace($fixture, [['update', $candidates[0]], ['update', $candidates[1]]]);

        $winners = array_keys(array_filter(
            $outcomes,
            static fn (array $outcome): bool => ($outcome['outcome'] ?? null) === ShowtimeUpdater::UPDATED
        ));
        $this->assertCount(1, $winners, 'Đúng một lần sửa được ghi: ' . json_encode($outcomes));
        $this->assertRejected(UpdateShowtimeException::STALE, $outcomes[1 - $winners[0]]);
        $this->assertSchedule($candidates[$winners[0]], $this->showtimeRow($fixture['showtimeId']));
    }

    /** @param array<string,mixed> $args @param array<string,mixed> $row */
    private function assertSchedule(array $args, array $row): void
    {
        $endsAt = $args['startsAt']->modify('+120 minutes');
        $this->assertSame([
            'starts_at' => $this->at($args['startsAt']),
            'ends_at' => $this->at($endsAt),
            'occupied_until' => $this->at($endsAt->modify('+' . $args['cleanupMinutes'] . ' minutes')),
            'sales_open_at' => $this->at($args['salesOpenAt']),
            'sales_close_at' => $this->at($args['salesCloseAt']),
            'cleanup_minutes' => $args['cleanupMinutes'],
            'format' => $args['format'],
            'language' => $args['language'],
        ], array_intersect_key($row, array_flip([
            'starts_at', 'ends_at', 'occupied_until', 'sales_open_at', 'sales_close_at',
            'cleanup_minutes', 'format', 'language',
        ])), 'Lịch sau race phải đúng toàn bộ của một lần sửa.');
    }

    /** @param array<string,mixed> $outcome */
    private function assertRejected(string $reason, array $outcome): void
    {
        $this->assertSame(['exception', $reason], [$outcome['outcome'] ?? null, $outcome['reason'] ?? null], json_encode($outcome));
    }

    /** @param list<array<string,mixed>> $outcomes @return array<string,array<string,mixed>> */
    private function byRole(array $outcomes): array
    {
        return array_column($outcomes, null, 'role');
    }

    /**
     * Mỗi worker là một tiến trình PHP với connection riêng. Observer giữ khóa record phòng; mở barrier
     * từng worker theo thứ tự và chỉ mở worker kế khi worker trước đã chờ đúng khóa đó, rồi nhả khóa.
     * InnoDB không hứa cấp khóa đúng thứ tự xếp hàng nên test kiểm theo kết quả thực tế.
     *
     * @param array<string,mixed> $fixture
     * @param list<array{0:string,1:?array<string,mixed>}> $workers vai và tham số updateDraft()
     * @return list<array<string,mixed>> kết quả theo thứ tự worker
     */
    private function runRoomLockRace(array $fixture, array $workers): array
    {
        $script = dirname(__DIR__, 2) . '/Support/showtime_cancel_publish_worker.php';
        $tmpDir = sys_get_temp_dir() . '/updrace-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($tmpDir, 0700, true));
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT'),
            self::TEST_SCHEMA
        );
        $observer = $this->newConnection(PDO::class);
        $procs = [];

        try {
            if ($observer->beginTransaction() !== true) {
                throw new RuntimeException('Observer không mở được transaction.');
            }
            $observer->prepare('SELECT id FROM rooms WHERE id = ? FOR UPDATE')->execute([$fixture['roomId']]);
            $observerId = (int) $observer->query('SELECT CONNECTION_ID()')->fetchColumn();

            foreach ($workers as $index => [$role, $args]) {
                $argv = [
                    PHP_BINARY, $script, $dsn, (string) getenv('CINEMA_DB_USER'), (string) $fixture['showtimeId'], $role,
                    "{$tmpDir}/go_{$index}", "{$tmpDir}/ready_{$index}.json", "{$tmpDir}/result_{$index}.json",
                ];
                if ($args !== null) {
                    $argv[] = json_encode([
                        'expectedUpdatedAt' => $args['expectedUpdatedAt'],
                        'startsAt' => $this->at($args['startsAt']),
                        'salesOpenAt' => $this->at($args['salesOpenAt']),
                        'salesCloseAt' => $this->at($args['salesCloseAt']),
                        'format' => $args['format'],
                        'language' => $args['language'],
                        'cleanupMinutes' => $args['cleanupMinutes'],
                    ], JSON_THROW_ON_ERROR);
                }
                $pipes = [];
                $proc = proc_open($argv, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, [
                    'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                    'HOME' => getenv('HOME') ?: '/tmp',
                    'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                ]);
                $this->assertIsResource($proc, "Không fork được worker {$role}.");
                $procs[$index] = ['proc' => $proc, 'pipes' => $pipes];
            }

            foreach (array_keys($workers) as $index) {
                $ready = $this->waitForWorkerFile("{$tmpDir}/ready_{$index}.json", $procs[$index], 30.0);
                file_put_contents("{$tmpDir}/go_{$index}", 'go');
                $this->assertTrue(
                    $this->waitForRoomLockWait((int) $ready['connection_id'], $observerId, (int) $fixture['roomId']),
                    "Worker {$index} ({$workers[$index][0]}) phải chờ đúng khóa record phòng trước khi nhả."
                );
            }

            $this->releaseObserver($observer);
            if ($this->cleanupBlocked !== null) {
                $this->fail('BLOCKED: ' . $this->cleanupBlocked);
            }

            $outcomes = [];
            foreach (array_keys($workers) as $index) {
                $outcomes[$index] = $this->waitForWorkerFile("{$tmpDir}/result_{$index}.json", $procs[$index], 60.0);
            }
            fwrite(STDERR, '[M8a race] ' . json_encode($outcomes) . PHP_EOL);

            return $outcomes;
        } finally {
            $this->releaseObserver($observer);
            foreach ($procs as $entry) {
                if (proc_get_status($entry['proc'])['running']) {
                    proc_terminate($entry['proc'], 9);
                }
                foreach ($entry['pipes'] as $pipe) {
                    fclose($pipe);
                }
                proc_close($entry['proc']);
            }
            array_map('unlink', glob($tmpDir . '/*') ?: []);
            rmdir($tmpDir);
        }
    }

    /** @param array{proc:resource,pipes:array<int,resource>} $entry @return array<string,mixed> */
    private function waitForWorkerFile(string $file, array $entry, float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        while (true) {
            clearstatcache(true, $file);
            $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
            if (!proc_get_status($entry['proc'])['running'] && !is_file($file)) {
                $this->fail("Worker thoát mà không ghi {$file}: " . stream_get_contents($entry['pipes'][2]));
            }
            if (microtime(true) > $deadline) {
                $this->fail("Hết giờ chờ {$file}.");
            }
            usleep(2000);
        }
    }

    private function waitForRoomLockWait(int $workerConnectionId, int $observerConnectionId, int $roomId): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM performance_schema.data_lock_waits waits
             JOIN performance_schema.data_locks requested
               ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads requester
               ON requester.THREAD_ID = requested.THREAD_ID
             JOIN performance_schema.data_locks blocking
               ON blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
             JOIN performance_schema.threads blocker
               ON blocker.THREAD_ID = blocking.THREAD_ID
             WHERE requested.OBJECT_SCHEMA = DATABASE()
               AND requested.OBJECT_NAME = 'rooms'
               AND requested.INDEX_NAME = 'PRIMARY'
               AND requested.LOCK_DATA = ?
               AND requester.PROCESSLIST_ID = ?
               AND blocker.PROCESSLIST_ID = ?"
        );
        $deadline = microtime(true) + 15.0;
        while (true) {
            $statement->execute([(string) $roomId, $workerConnectionId, $observerConnectionId]);
            if ((int) $statement->fetchColumn() > 0) {
                return true;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(2000);
        }
    }

    private function restoreLockWaitTimeout(int $seconds): void
    {
        try {
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $seconds);
        } catch (Throwable $e) {
            $this->cleanupErrors[] = 'restore innodb_lock_wait_timeout: ' . get_class($e) . ': ' . $e->getMessage();
        }
    }

    /**
     * Observer chỉ giữ locking read, không có ghi và không commit, nên rollback ở đây không phải
     * "rollback mù sau commit". Không xác nhận được rollback ⇒ chặn cleanup thay vì ném, để
     * không che lỗi gốc của test.
     */
    private function releaseObserver(PDO $observer): void
    {
        try {
            if ($observer->inTransaction() && $observer->rollBack() !== true) {
                throw new RuntimeException('observer rollBack() trả về false.');
            }
            if ($observer->inTransaction()) {
                throw new RuntimeException('observer vẫn còn transaction sau rollBack().');
            }
        } catch (Throwable $e) {
            $this->cleanupBlocked = 'observer rollback chưa xác nhận, khóa phòng có thể còn giữ: '
                . get_class($e) . ': ' . $e->getMessage();
        }
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /**
     * @return array{cinemaId:int,roomId:int,seatTypeId:int,seatId:int,movieId:int,showtimeId:int,
     *               token:string,now:DateTimeImmutable,startsAt:DateTimeImmutable}
     */
    private function makeFixture(string $status = 'draft', bool $withPrice = false, ?string $updatedAt = null): array
    {
        $tag = bin2hex(random_bytes(5));
        $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute([self::PREFIX . 'c-' . $tag, 'Updater Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->track('cinemas');

        $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, self::PREFIX . 'r-' . $tag, 'Room ' . $tag]);
        $roomId = $this->track('rooms');

        $this->pdo->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute([self::PREFIX . 'st-' . $tag, 'Ghế updater']);
        $seatTypeId = $this->track('seat_types');

        $this->pdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
             VALUES (?, ?, ?, ?, 1, 1, 1)'
        )->execute([$roomId, $seatTypeId, 'U1-1', 'A']);
        $seatId = $this->track('seats');

        $this->pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, ?)'
        )->execute([self::PREFIX . 'm-' . $tag, 'Phim updater ' . $tag, 'published']);
        $movieId = $this->track('movies');

        $now = $this->dbNow();
        $startsAt = $now->modify('+3 days');
        $token = $updatedAt ?? $this->at($now);
        $showtimeId = $this->insertShowtime($roomId, $movieId, $startsAt, $status, $token);

        if ($withPrice) {
            $this->pdo->prepare(
                'INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
                 VALUES (?, ?, ?, 75000, 0, 1)'
            )->execute([$cinemaId, $seatTypeId, '2D']);
            $this->track('price_rules');
        }

        return compact('cinemaId', 'roomId', 'seatTypeId', 'seatId', 'movieId', 'showtimeId', 'token', 'now', 'startsAt');
    }

    /** Suất 120 phút, dọn 15 phút, cửa sổ bán hợp lệ; ghi `updated_at` tường minh làm token. */
    private function insertShowtime(
        int $roomId,
        int $movieId,
        DateTimeImmutable $startsAt,
        string $status,
        string $updatedAt
    ): int {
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
            $this->at($startsAt->modify('-2 days')),
            $this->at($startsAt->modify('-1 hour')),
            self::PREFIX . 'show-' . bin2hex(random_bytes(5)),
            '2D',
            'vi',
            $status,
            '2026-01-01 00:00:00.000001',
            $updatedAt,
        ]);

        return $this->track('showtimes');
    }

    /** @param array{roomId:int,seatTypeId:int,seatId:int,showtimeId:int,now:DateTimeImmutable} $fixture */
    private function seedDependent(array $fixture, string $kind): void
    {
        $expiresAt = $this->at($fixture['now']->modify('+10 minutes'));
        match ($kind) {
            'inventory' => $this->pdo->prepare(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id,
                        seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                        seat_type_snapshot, price_vnd, status)
                 VALUES (?, ?, ?, ?, 'U1-1', 'A', 1, 1, 'Ghế updater', 75000, 'available')"
            )->execute([$fixture['showtimeId'], $fixture['seatId'], $fixture['roomId'], $fixture['seatTypeId']]),
            'hold' => $this->pdo->prepare(
                "INSERT INTO seat_holds (public_code, showtime_id, status, expires_at, hard_expires_at,
                                         created_at, updated_at)
                 VALUES (?, ?, 'released', ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            )->execute([self::PREFIX . 'h-' . bin2hex(random_bytes(6)), $fixture['showtimeId'], $expiresAt, $expiresAt]),
            'booking' => $this->pdo->prepare(
                "INSERT INTO bookings (public_code, showtime_id, customer_name, customer_email,
                                       subtotal_vnd, discount_vnd, total_vnd, currency, status,
                                       expires_at, created_at, updated_at)
                 VALUES (?, ?, 'Updater Test', 'updater@example.com', 0, 0, 0, 'VND', 'cancelled',
                         ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            )->execute([self::PREFIX . 'b-' . bin2hex(random_bytes(6)), $fixture['showtimeId'], $expiresAt]),
        };

        // Inventory dọn theo showtime ID của test; hold/booking dọn theo ID riêng.
        if ($kind === 'hold') {
            $this->track('seat_holds');
        } elseif ($kind === 'booking') {
            $this->track('bookings');
        }
    }

    /**
     * Tham số đặt tên cho `updateDraft()`; mặc định là lịch hợp lệ khác lịch fixture.
     *
     * @param array<string,mixed> $fixture
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function args(array $fixture, array $overrides = []): array
    {
        $startsAt = $fixture['now']->modify('+4 days');

        return $overrides + [
            'showtimeId' => $fixture['showtimeId'],
            'expectedUpdatedAt' => $fixture['token'],
            'startsAt' => $startsAt,
            'salesOpenAt' => $startsAt->modify('-2 days'),
            'salesCloseAt' => $startsAt->modify('-1 hour'),
            'format' => '2D',
            'language' => 'vi',
            'cleanupMinutes' => 15,
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array{outcome:string,showtimeId:int,updatedAt:string}
     */
    private function update(array $args, ?ShowtimeUpdater $updater = null): array
    {
        return ($updater ?? $this->updater)->updateDraft(...$args);
    }

    /** @param array<string,mixed> $args */
    private function rejected(array $args, ?ShowtimeUpdater $updater = null): UpdateShowtimeException
    {
        try {
            $this->update($args, $updater);
        } catch (UpdateShowtimeException $e) {
            return $e;
        }
        $this->fail('updateDraft() phải bị từ chối.');
    }

    private function installFailUpdateTrigger(int $showtimeId): void
    {
        $this->createOwnedTrigger(
            "BEGIN
                 IF NEW.id = {$showtimeId} THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'updtest-update-failure';
                 END IF;
             END"
        );
    }

    // ==============================================================
    // Trigger ownership
    // ==============================================================

    /**
     * Tạo trigger BEFORE UPDATE trên `showtimes` với tên ngẫu nhiên chưa tồn tại.
     *
     * Chuyển trạng thái: ghi 'unconfirmed' TRƯỚC CREATE; chỉ lên 'owned' khi CREATE trả thành công
     * rõ ràng VÀ catalog khớp fingerprint. CREATE ném lỗi, trả false hay lookup catalog lỗi đều giữ
     * 'unconfirmed' (không bao giờ promote chỉ vì thấy tên) và không DROP ngay. CREATE TRIGGER là DDL
     * commit ngầm, nên chỉ chạy khi connection không có transaction; rollback không xóa trigger.
     */
    private function createOwnedTrigger(string $body): string
    {
        $this->assertTriggerDdlAllowed();
        $name = 'trg_updtest_' . bin2hex(random_bytes(8));
        if ($this->triggerCatalogRow($name) !== null) {
            $this->fail("BLOCKED: trigger {$name} đã tồn tại; không tạo hay xóa trigger không thuộc test.");
        }

        $this->ownedTriggers[$name] = ['state' => 'unconfirmed', 'body' => $body];
        $result = $this->pdo->exec(
            'CREATE TRIGGER `' . self::TEST_SCHEMA . "`.`{$name}` BEFORE UPDATE ON `"
            . self::TEST_SCHEMA . "`.`showtimes` FOR EACH ROW {$body}"
        );
        if ($result === false) {
            throw new RuntimeException("CREATE TRIGGER {$name} trả về false; giữ trạng thái unconfirmed.");
        }

        // CREATE đã thành công rõ ràng; vẫn phải khớp catalog mới coi là owned.
        $row = $this->triggerCatalogRow($name);
        if ($row === null) {
            $this->ownedTriggers[$name]['state'] = 'removed';
            $this->fail("CREATE TRIGGER {$name} thành công nhưng catalog không có trigger.");
        }
        $mismatch = $this->triggerFingerprintMismatch($row, $body);
        if ($mismatch !== null) {
            $this->fail("Trigger {$name} không khớp fingerprint ({$mismatch}); giữ unconfirmed, không DROP.");
        }

        $this->ownedTriggers[$name]['state'] = 'owned';
        return $name;
    }

    /**
     * Fallback-an toàn: chỉ trạng thái 'owned' mới vào nhánh DROP. Lỗi ghi vào cleanupErrors thay vì
     * ném, để finally không che lỗi gốc; trigger chưa 'removed' sẽ chặn việc nhả lock ở tearDown.
     */
    private function dropOwnedTriggers(): void
    {
        foreach ($this->ownedTriggers as $name => $trigger) {
            if ($trigger['state'] === 'removed') {
                continue;
            }

            try {
                $this->assertTriggerDdlAllowed();
                $row = $this->triggerCatalogRow($name);

                if ($trigger['state'] !== 'owned') {
                    if ($row === null) {
                        // Catalog xác nhận không có ⇒ CREATE chưa từng tạo; kết thúc tracking.
                        $this->ownedTriggers[$name]['state'] = 'removed';
                        continue;
                    }
                    throw new RuntimeException(
                        'trigger tồn tại nhưng ownership chưa được chứng minh; KHÔNG DROP, cần kiểm tra thủ công.'
                    );
                }

                if ($row === null) {
                    $this->ownedTriggers[$name]['state'] = 'removed';
                    continue;
                }
                $mismatch = $this->triggerFingerprintMismatch($row, $trigger['body']);
                if ($mismatch !== null) {
                    throw new RuntimeException("catalog không còn khớp fingerprint ({$mismatch}); KHÔNG DROP.");
                }

                // DROP lỗi ⇒ outcome chưa rõ: giữ 'owned', không tuyên bố đã dọn.
                if ($this->pdo->exec('DROP TRIGGER `' . self::TEST_SCHEMA . "`.`{$name}`") === false) {
                    throw new RuntimeException('DROP TRIGGER trả về false.');
                }
                if ($this->triggerCatalogRow($name) !== null) {
                    throw new RuntimeException('Trigger vẫn còn trong catalog sau DROP.');
                }
                $this->ownedTriggers[$name]['state'] = 'removed';
            } catch (Throwable $e) {
                $this->cleanupErrors[] = "TRIGGER {$name} [{$trigger['state']}]: " . get_class($e) . ': ' . $e->getMessage();
            }
        }
    }

    /**
     * Fingerprint khớp DDL test đã gửi: schema/bảng, timing/event, thân trigger và definer là account hiện tại.
     *
     * @param array<string,mixed> $row
     */
    private function triggerFingerprintMismatch(array $row, string $body): ?string
    {
        $currentUser = (string) $this->pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        $expected = [
            'EVENT_OBJECT_SCHEMA' => self::TEST_SCHEMA,
            'EVENT_OBJECT_TABLE' => 'showtimes',
            'ACTION_TIMING' => 'BEFORE',
            'EVENT_MANIPULATION' => 'UPDATE',
            'ACTION_STATEMENT' => trim($body),
            'DEFINER' => $currentUser,
        ];
        foreach ($expected as $column => $value) {
            $actual = $column === 'ACTION_STATEMENT' ? trim((string) $row[$column]) : (string) $row[$column];
            if ($actual !== $value) {
                return $column;
            }
        }
        return null;
    }

    private function assertTriggerDdlAllowed(): void
    {
        if ($this->cleanupBlocked !== null) {
            throw new RuntimeException('Cleanup đang bị chặn: ' . $this->cleanupBlocked);
        }
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Connection còn transaction; DDL trigger sẽ commit ngầm.');
        }
        $this->assertLockHeldByThisConnection();
        $schema = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($schema !== self::TEST_SCHEMA) {
            throw new RuntimeException("DDL trigger chỉ được chạy trên " . self::TEST_SCHEMA . ", đang ở '{$schema}'.");
        }
    }

    /**
     * Row catalog của trigger trong schema test, hoặc null nếu không có. Lookup lỗi thì ném:
     * caller giữ nguyên trạng thái hiện tại (fail-closed), không đoán.
     *
     * @return array<string,mixed>|null
     */
    private function triggerCatalogRow(string $name): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT EVENT_OBJECT_SCHEMA, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION,
                    ACTION_STATEMENT, DEFINER
             FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ?'
        );
        $statement->execute([self::TEST_SCHEMA, $name]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 1) {
            throw new RuntimeException("Catalog trả nhiều hơn một trigger tên {$name}.");
        }

        return $rows[0] ?? null;
    }

    /**
     * Pha DML trên PDO phụ (seam commit/rollback). PDO chính vẫn là coordinator duy nhất giữ
     * advisory lock; PDO phụ không lấy lock. Kiểm lock trên coordinator ngay trước và ngay sau
     * pha: hai lần kiểm KHÔNG nguyên tử, không loại trừ coordinator mất kết nối giữa pha.
     * Không xác minh được ⇒ chặn cleanup, không reconnect.
     *
     * @template T
     * @param callable(): T $phase
     * @return T
     */
    private function withCoordinatorLock(callable $phase): mixed
    {
        try {
            $this->assertLockHeldByThisConnection();
        } catch (Throwable $e) {
            $this->cleanupBlocked = 'coordinator lock không xác minh được trước pha DML phụ: ' . $e->getMessage();
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }

        try {
            $result = $phase();
        } finally {
            try {
                $this->assertLockHeldByThisConnection();
            } catch (Throwable $e) {
                // Không ném trong finally để không che lỗi gốc của pha; tearDown sẽ BLOCK.
                $this->cleanupBlocked = 'coordinator lock không xác minh được sau pha DML phụ: ' . $e->getMessage();
            }
        }

        if ($this->cleanupBlocked !== null) {
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }
        return $result;
    }

    // ==============================================================
    // Exclusive verify-DB guard
    // ==============================================================

    private function acquireExclusiveLock(): void
    {
        $statement = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute([self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS]);
        $acquired = $statement->fetchColumn();
        // 1 = lấy được; 0 = timeout; NULL = lỗi. Chỉ 1 mới đi tiếp.
        if ($acquired === null || (string) $acquired !== '1') {
            $this->fail('BLOCKED: không lấy được advisory lock ' . self::LOCK_NAME
                . ' (GET_LOCK = ' . var_export($acquired, true) . ').');
        }
        $this->lockHeld = true;
        $this->assertLockHeldByThisConnection();
    }

    /** Lock là theo session, không theo transaction: DDL commit ngầm không làm mất lock. */
    private function assertLockHeldByThisConnection(): void
    {
        $statement = $this->pdo->prepare('SELECT IS_USED_LOCK(?) AS holder, CONNECTION_ID() AS me');
        $statement->execute([self::LOCK_NAME]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['holder'] === null || (string) $row['holder'] !== (string) $row['me']) {
            throw new RuntimeException('Advisory lock ' . self::LOCK_NAME . ' không do connection DML của test giữ.');
        }
    }

    private function releaseExclusiveLock(): void
    {
        $this->assertLockHeldByThisConnection();
        $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([self::LOCK_NAME]);
        $released = $statement->fetchColumn();
        if ($released === null || (string) $released !== '1') {
            throw new RuntimeException('RELEASE_LOCK = ' . var_export($released, true) . '.');
        }

        // GET_LOCK tái nhập được: sau RELEASE, connection này không được còn giữ lock.
        $check = $this->pdo->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        $check->execute([self::LOCK_NAME]);
        $stillMine = $check->fetchColumn();
        if ($stillMine !== null && (string) $stillMine !== '0') {
            throw new RuntimeException('Connection vẫn giữ advisory lock sau RELEASE_LOCK.');
        }

        // Chỉ clear sau khi mọi điều kiện PASS. Lock theo session: nếu connection đã mất, server tự
        // nhả lock và cờ này không còn ý nghĩa bảo vệ.
        $this->lockHeld = false;
    }

    /**
     * Không có quyền PROCESS thì chỉ thấy session cùng account; session Sleep có thể là
     * connection còn mở của test trước trong cùng tiến trình PHPUnit nên không tính.
     */
    private function assertNoForeignActiveSessions(): void
    {
        $statement = $this->pdo->prepare(
            "SELECT ID, COMMAND, STATE FROM information_schema.PROCESSLIST
             WHERE ID <> CONNECTION_ID() AND DB = ? AND COMMAND NOT IN ('Sleep', 'Daemon')"
        );
        $statement->execute([self::TEST_SCHEMA]);
        $active = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($active !== []) {
            $this->fail('BLOCKED: có session khác đang chạy lệnh trên ' . self::TEST_SCHEMA . ': '
                . json_encode($active, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * @template T of PDO
     * @param class-string<T> $class
     * @return T
     */
    private function newConnection(string $class): PDO
    {
        return new $class(
            sprintf(
                'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
                getenv('CINEMA_DB_HOST'),
                getenv('CINEMA_DB_PORT')
            ),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    private function track(string $table): int
    {
        $id = (int) $this->pdo->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function dbNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            (string) $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),
            new DateTimeZone('UTC')
        );
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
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
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "Showtime {$showtimeId} phải tồn tại để snapshot.");

        foreach (['id', 'movie_id', 'room_id', 'duration_minutes_snapshot', 'cleanup_minutes', 'layout_version'] as $column) {
            $row[$column] = (int) $row[$column];
        }

        return $row;
    }

    private function inventoryCount(int $showtimeId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ?');
        $statement->execute([$showtimeId]);
        return (int) $statement->fetchColumn();
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function protectedRows(): array
    {
        $rows = [];
        foreach (self::PROTECTED_TABLES as $table => $orderBy) {
            $rows[$table] = $this->pdo->query("SELECT * FROM {$table} ORDER BY {$orderBy}")->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    /**
     * Toàn row của mọi bảng nghiệp vụ test có thể chạm (kể cả timestamp), sắp theo PK.
     * Chỉ đọc dữ liệu row nên AUTO_INCREMENT tăng không bị tính là thay đổi.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function databaseState(): array
    {
        $state = [];
        foreach (self::BASELINE_TABLES as $table => $orderBy) {
            $state[$table] = $this->pdo->query("SELECT * FROM {$table} ORDER BY {$orderBy}")->fetchAll(PDO::FETCH_ASSOC);
        }
        return $state + $this->protectedRows();
    }

    /** Xóa theo thứ tự FK, chỉ đúng ID test đã ghi; mỗi ID phải còn và bị xóa đúng một lần. */
    private function deleteOwned(): void
    {
        // Inventory chỉ có thể là của suất do test tạo (seed trực tiếp hoặc Publisher).
        $this->deleteWhereIn('showtime_seats', 'showtime_id', $this->ids['showtimes'] ?? [], false);
        foreach (['bookings', 'seat_holds', 'price_rules', 'showtimes', 'seats', 'seat_types', 'rooms', 'movies', 'cinemas'] as $table) {
            $this->deleteWhereIn($table, 'id', $this->ids[$table] ?? [], true);
            unset($this->ids[$table]);
        }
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
            throw new RuntimeException(
                "DELETE {$table} xóa {$statement->rowCount()} row, kỳ vọng đúng " . count($ids) . ' ID fixture.'
            );
        }
    }
}

/** Commit thật rồi mô phỏng client mất ACK. */
final class UpdaterCommitSucceedsThenLosesAckPdo extends PDO
{
    public bool $realCommitSucceeded = false;
    public int $commitAttempts = 0;

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        $this->commitAttempts++;
        parent::commit();
        $this->realCommitSucceeded = true;
        throw new PDOException('updater simulated lost commit acknowledgement');
    }
}

/** Rollback thật rồi mô phỏng mất ACK. */
final class UpdaterRollbackSucceedsThenLosesAckPdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function rollBack(): bool
    {
        parent::rollBack();
        throw new PDOException('updater simulated lost rollback acknowledgement');
    }
}
