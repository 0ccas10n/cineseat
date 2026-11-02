<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use App\Tests\Integration\Auth\AuthFixtureTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * @group integration
 *
 * Test fixture đợt 3 (Holds + Bookings + Concessions). Tận dụng fixture
 * đợt 1+2 đã có sẵn (1 cinema, 2 rooms, 126 seats, 3 movies, 2 seat_types,
 * 4 showtime_seats ở 3 open showtimes).
 *
 * Phạm vi:
 *   - 2 concessions (sku w3fix-bap, w3fix-pepsi).
 *   - 2 seat_holds (cả 2 session_id=NULL, showtime=w2show-open-1).
 *   - 2 bookings (cả 2 user_id=NULL, session_id=NULL; 1 hold1 với total=100k,
 *     1 hold2 với subtotal 120k/discount 20k/total 100k). Mỗi booking
 *     có 1 booking_item (2 ghế khác nhau trong w2show-open-1).
 *   - 2 booking_concessions (1 cho mỗi concession, gắn vào booking 1).
 *   - Idempotency: chạy 2 lần không tăng số row.
 *   - Guardrail: env sai / dbName cấm / SELECT DATABASE() mismatch → từ chối.
 *   - Rollback: PDOException trong transaction → rollback toàn bộ.
 *
 * Cô lập:
 *   - setUp kiểm env verify + identity (gồm @@server_uuid) trước mọi DML.
 *   - Fixture đợt 1+2 là prerequisite: thiếu thì fail, KHÔNG tự seed.
 *   - setUp từ chối chạy nếu đã có row w3fix-* từ trước, nên row mang đúng khóa
 *     fixture của runWave3 sau đó do test tạo → chỉ xóa id đó theo thứ tự FK.
 *     Trước DELETE kiểm mọi bảng phụ thuộc (kể cả booking_access_tokens CASCADE);
 *     có row ngoài fixture thì fail, không xóa.
 *   - Không UPDATE showtime_seats (runWave3 không ghi bảng này). Một ghế control
 *     'held' do test sở hữu chứng minh inventory được giữ nguyên theo từng row.
 *   - Giả định DB verify được dùng độc quyền trong lúc test chạy; không an toàn
 *     khi chạy song song với writer khác.
 */
final class Wave3SeedTest extends TestCase
{
    use AuthFixtureTrait;

    /** Khóa ổn định mà runWave3 dùng để tạo fixture (xem seed_runner.php). */
    private const FIXTURE_CONCESSION_SKUS = ['w3fix-bap', 'w3fix-pepsi'];
    private const FIXTURE_HOLD_CODES = ['w3fix-hold-1', 'w3fix-hold-2'];
    private const FIXTURE_BOOKING_CODES = ['w3fix-bk-1', 'w3fix-bk-2'];

    /** @var int[] concession ids do test này tạo. */
    private array $concessionIds = [];
    /** @var int[] seat_hold ids do test này tạo. */
    private array $seatHoldIds = [];
    /** @var int[] booking ids do test này tạo. */
    private array $bookingIds = [];

    private PDO $pdo;
    private array $beforeCounts = [];
    /** @var array<string,array<string,mixed>> showtime_seats theo PK, chụp sau khi tạo ghế control. */
    private array $inventoryBefore = [];
    /** Chỉ true khi setUp đã xác nhận DB chưa có row w3fix-* nào từ trước. */
    private bool $ownershipVerified = false;
    private bool $baselineCaptured = false;
    /** True khi trạng thái DB chưa xác định; tearDown không được chạy DML nữa. */
    private bool $cleanupBlocked = false;
    private ?int $controlHoldId = null;
    private ?int $controlShowtimeId = null;
    private ?int $controlSeatId = null;

    protected function setUp(): void
    {
        // Kiểm env trước khi kết nối, không cho dùng giá trị fallback.
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();
        $this->pdo = $this->authPdo();

        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
        $existing = array_map(static fn($r) => $r[0], $tables);
        foreach (['concessions', 'seat_holds', 'bookings', 'booking_items', 'booking_concessions',
                  'booking_access_tokens', 'payment_transactions', 'tickets'] as $t) {
            $this->assertContains(
                $t, $existing,
                "Bảng '{$t}' chưa có. Chạy migrate trước."
            );
        }

        // Fixture đợt 2 là prerequisite; test không tự seed để không tạo dữ liệu
        // ngoài quyền sở hữu rồi coi nhầm là baseline.
        $open1Ids = $this->pdo->query(
            "SELECT id FROM showtimes WHERE movie_title_snapshot = 'w2show-open-1'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(
            1,
            $open1Ids,
            'Cần đúng một showtime w2show-open-1 (fixture đợt 2); seed đợt 1+2 có phê duyệt trước khi chạy test.'
        );
        $open1Id = (int) $open1Ids[0];
        $open1Seats = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = {$open1Id}"
        )->fetchColumn();
        $this->assertGreaterThanOrEqual(2, $open1Seats, 'w2show-open-1 cần ≥2 ghế inventory cho runWave3.');

        // runWave3 idempotent theo khóa w3fix-*: nếu row đã có từ trước, test
        // không phân biệt được row nào do mình tạo, nên dừng thay vì xóa nhầm.
        foreach ([
            'concessions' => 'sku',
            'seat_holds' => 'public_code',
            'bookings' => 'public_code',
        ] as $table => $column) {
            $existingFixture = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM {$table} WHERE {$column} LIKE 'w3fix-%'"
            )->fetchColumn();
            $this->assertSame(
                0,
                $existingFixture,
                "Bảng {$table} đã có row w3fix-* từ trước; dọn thủ công sau khi xác minh rồi chạy lại."
            );
        }
        // Ghế control sót từ lần chạy trước không phải baseline; chỉ báo, không tự dọn.
        $staleControls = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM seat_holds WHERE public_code LIKE 'w3ctl-hold-%'"
        )->fetchColumn();
        $this->assertSame(
            0,
            $staleControls,
            'Còn seat_hold w3ctl-hold-* từ lần chạy trước; xác minh và dọn thủ công rồi chạy lại.'
        );

        $this->beforeCounts = $this->snapshotTableCounts();
        $this->ownershipVerified = true;

        $this->createInventoryControl($open1Id);
        // Không dựa vào việc PHPUnit gọi tearDown sau lỗi setUp: ghế control đã commit
        // thì dọn ngay tại đây rồi mới báo lỗi gốc.
        try {
            $this->inventoryBefore = $this->snapshotInventory();
            // Không có ghế control 'held' thì so sánh inventory không chứng minh được gì.
            $controlKey = $this->controlShowtimeId . ':' . $this->controlSeatId;
            $this->assertArrayHasKey($controlKey, $this->inventoryBefore);
            $this->assertSame('held', $this->inventoryBefore[$controlKey]['status']);
            $this->assertSame((string) $this->controlHoldId, (string) $this->inventoryBefore[$controlKey]['hold_id']);
        } catch (Throwable $e) {
            $controlDescription = $this->describeControl();
            $controlError = $this->deleteInventoryControl();
            // tearDown không dọn lại: hoặc đã dọn xong, hoặc cần điều tra thủ công.
            $this->cleanupBlocked = true;
            $this->fail(sprintf(
                'setUp lỗi sau khi tạo ghế control (%s: %s)%s',
                get_class($e),
                $e->getMessage(),
                $controlError === null
                    ? ' | đã dọn ghế control.'
                    : ' | cleanup ghế control: ' . $controlError . $controlDescription . '.'
            ));
        }
        $this->baselineCaptured = true;
    }

    protected function tearDown(): void
    {
        if (!$this->ownershipVerified || $this->cleanupBlocked) {
            return;
        }

        // Gom lỗi để lỗi gốc không bị che, và ghế control vẫn được dọn khi transaction đã an toàn.
        $errors = [];

        // runWave3 chỉ rollback khi PDOException; RuntimeException để lại transaction mở.
        $rollbackError = $this->rollbackIfOpen();
        if ($rollbackError !== null) {
            $this->cleanupBlocked = true;
            $this->fail('Không xác nhận được rollback, đã bỏ qua cleanup: ' . $rollbackError . $this->describeControl() . '.');
        }

        $owned = ['bookings' => [], 'holds' => [], 'concessions' => []];
        try {
            $owned = $this->captureOwnedFixture();
            $wave3Error = $this->deleteOwnedFixture($owned);
        } catch (Throwable $e) {
            $wave3Error = $this->describeCleanupFailure($e, false);
        }
        if ($wave3Error !== null) {
            $errors[] = sprintf(
                'Cleanup fixture đợt 3 chưa hoàn tất (%s); còn lại bookings=[%s] seat_holds=[%s] concessions=[%s]',
                $wave3Error,
                implode(',', $owned['bookings']),
                implode(',', $owned['holds']),
                implode(',', $owned['concessions'])
            );
        }

        // Commit/rollback không xác định: không chạy thêm gì trên connection này.
        if (!$this->cleanupBlocked && $this->baselineCaptured) {
            // Trước khi dọn ghế control: inventory phải giữ nguyên từng row, kể cả ghế 'held'.
            try {
                $inventoryAfter = $this->snapshotInventory();
                if ($inventoryAfter !== $this->inventoryBefore) {
                    $errors[] = 'Inventory regression: ' . $this->describeInventoryDiff($this->inventoryBefore, $inventoryAfter);
                }
            } catch (Throwable $e) {
                $errors[] = 'Không chụp được inventory sau test: ' . get_class($e) . ': ' . $e->getMessage();
            }
        }

        $controlDescription = $this->describeControl();
        if (!$this->cleanupBlocked) {
            $controlError = $this->deleteInventoryControl();
            if ($controlError !== null) {
                $errors[] = 'Cleanup ghế control chưa hoàn tất (' . $controlError . ')' . $controlDescription;
            }
        }

        // Số row chỉ là kiểm tra cho đường thành công; khi đã có lỗi thì các lỗi trên đủ để điều tra.
        if ($errors === [] && !$this->cleanupBlocked) {
            if ($this->baselineCaptured) {
                $expectedInventory = $this->inventoryBefore;
                unset($expectedInventory[$this->controlShowtimeId . ':' . $this->controlSeatId]);
                $this->assertSame($expectedInventory, $this->snapshotInventory());
            }
            $this->assertSame(
                $this->beforeCounts,
                $this->snapshotTableCounts(),
                'Cleanup phải trả mọi bảng về đúng số row trước test.'
            );
        }

        if ($errors !== [] || $this->cleanupBlocked) {
            $this->fail(implode(' | ', $errors ?: ['Trạng thái transaction không xác định']) . $this->describeControl() . '.');
        }
    }

    /**
     * Ghế 'held' trên một seat_hold riêng của test: broad UPDATE cũ sẽ reset ghế này,
     * nên so sánh inventory theo row mới có ý nghĩa.
     */
    private function createInventoryControl(int $showtimeId): void
    {
        $runnerSeats = $this->pdo->query(
            "SELECT s.row_index, s.col_index
               FROM showtime_seats ss
               JOIN seats s ON s.id = ss.seat_id
              WHERE ss.showtime_id = {$showtimeId}
              ORDER BY s.row_index ASC, s.col_index ASC
              LIMIT 2"
        )->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $runnerSeats);

        // Ghế control phải xếp sau 2 ghế runWave3 chọn, để không đổi booking_items của fixture.
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.room_id, s.seat_type_id, s.code, s.row_label, s.row_index, s.col_index,
                    st.code AS seat_type_code
               FROM showtimes sh
               JOIN seats s ON s.room_id = sh.room_id
               JOIN seat_types st ON st.id = s.seat_type_id
              WHERE sh.id = ?
                AND (s.row_index, s.col_index) > (?, ?)
                AND NOT EXISTS (SELECT 1 FROM showtime_seats x WHERE x.showtime_id = sh.id AND x.seat_id = s.id)
              ORDER BY s.row_index DESC, s.col_index DESC
              LIMIT 1'
        );
        $stmt->execute([$showtimeId, (int) $runnerSeats[1]['row_index'], (int) $runnerSeats[1]['col_index']]);
        $seat = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($seat, 'Không còn ghế trống sau 2 ghế fixture để tạo ghế control.');

        $holdCode = 'w3ctl-hold-' . bin2hex(random_bytes(8));
        $commitAttempted = false;
        $holdId = null;
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare(
                "INSERT INTO seat_holds (public_code, session_id, showtime_id, status, expires_at,
                                         hard_expires_at, created_at, updated_at)
                 VALUES (?, NULL, ?, 'active', UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE,
                         UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            )->execute([$holdCode, $showtimeId]);
            $holdId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare(
                "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id, seat_code_snapshot,
                                             row_label_snapshot, col_index_snapshot, row_index_snapshot,
                                             seat_type_snapshot, price_vnd, status, hold_id, booking_id,
                                             expires_at, version, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'held', ?, NULL,
                         UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE, 7, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            )->execute([
                $showtimeId,
                (int) $seat['id'],
                (int) $seat['room_id'],
                (int) $seat['seat_type_id'],
                $seat['code'],
                $seat['row_label'],
                (int) $seat['col_index'],
                (int) $seat['row_index'],
                $seat['seat_type_code'],
                $holdId,
            ]);
            $commitAttempted = true;
            if ($this->pdo->commit() !== true || $this->pdo->inTransaction()) {
                throw new RuntimeException('commit() không xác nhận được.');
            }
        } catch (Throwable $e) {
            // Commit đã gửi đi thì không biết row có tồn tại không: không rollback/retry, chặn cleanup.
            $error = $commitAttempted ? 'commit không xác định' : $this->rollbackIfOpen();
            if ($commitAttempted || $error !== null) {
                $this->cleanupBlocked = true;
            }
            $this->fail(sprintf(
                'Tạo ghế control thất bại (%s: %s; %s); có thể còn seat_hold public_code=%s, showtime_seats (%d,%d).',
                get_class($e),
                $e->getMessage(),
                $error ?? 'đã rollback',
                $holdCode,
                $showtimeId,
                (int) $seat['id']
            ));
        }

        $this->controlHoldId = $holdId;
        $this->controlShowtimeId = $showtimeId;
        $this->controlSeatId = (int) $seat['id'];
    }

    private function deleteInventoryControl(): ?string
    {
        if ($this->controlHoldId === null) {
            return null;
        }

        $commitAttempted = false;
        try {
            $this->pdo->beginTransaction();
            $bookingRefs = $this->pdo->prepare('SELECT COUNT(*) FROM bookings WHERE hold_id = ?');
            $bookingRefs->execute([$this->controlHoldId]);
            $itemRefs = $this->pdo->prepare('SELECT COUNT(*) FROM booking_items WHERE showtime_id = ? AND seat_id = ?');
            $itemRefs->execute([$this->controlShowtimeId, $this->controlSeatId]);
            if ((int) $bookingRefs->fetchColumn() !== 0 || (int) $itemRefs->fetchColumn() !== 0) {
                throw new RuntimeException('ghế/hold control đang bị tham chiếu bởi dữ liệu ngoài test');
            }

            // PK do test INSERT thành công (chưa tồn tại trước) + hold_id riêng của test chứng minh
            // đây là row control. Nếu row đã bị gắn booking thì quyền sở hữu không còn rõ: không xóa.
            $seatDelete = $this->pdo->prepare(
                'DELETE FROM showtime_seats
                  WHERE showtime_id = ? AND seat_id = ? AND hold_id = ? AND booking_id IS NULL'
            );
            $seatDelete->execute([$this->controlShowtimeId, $this->controlSeatId, $this->controlHoldId]);
            $holdDelete = $this->pdo->prepare('DELETE FROM seat_holds WHERE id = ?');
            $holdDelete->execute([$this->controlHoldId]);
            if ($seatDelete->rowCount() !== 1 || $holdDelete->rowCount() !== 1) {
                throw new RuntimeException('số row control bị xóa khác 1');
            }

            $commitAttempted = true;
            if ($this->pdo->commit() !== true || $this->pdo->inTransaction()) {
                throw new RuntimeException('commit() không xác nhận được.');
            }
        } catch (Throwable $e) {
            return $this->describeCleanupFailure($e, $commitAttempted);
        }

        $this->controlHoldId = null;
        return null;
    }

    /**
     * Chỉ lấy row mang đúng khóa fixture của runWave3; setUp đã chứng minh chúng
     * chưa tồn tại trước test, nên đây là row do test tạo.
     *
     * @return array{bookings:int[],holds:int[],concessions:int[]}
     */
    private function captureOwnedFixture(): array
    {
        $ids = function (string $table, string $column, array $keys): array {
            $in = implode(',', array_map(fn(string $key): string => $this->pdo->quote($key), $keys));
            return array_map(
                'intval',
                $this->pdo->query("SELECT id FROM {$table} WHERE {$column} IN ({$in})")->fetchAll(PDO::FETCH_COLUMN)
            );
        };

        return [
            'bookings' => $ids('bookings', 'public_code', self::FIXTURE_BOOKING_CODES),
            'holds' => $ids('seat_holds', 'public_code', self::FIXTURE_HOLD_CODES),
            'concessions' => $ids('concessions', 'sku', self::FIXTURE_CONCESSION_SKUS),
        ];
    }

    /** @param array{bookings:int[],holds:int[],concessions:int[]} $owned */
    private function deleteOwnedFixture(array $owned): ?string
    {
        if ($owned['bookings'] === [] && $owned['holds'] === [] && $owned['concessions'] === []) {
            return null;
        }
        $bookings = implode(',', $owned['bookings'] ?: [0]);
        $holds = implode(',', $owned['holds'] ?: [0]);
        $concessions = implode(',', $owned['concessions'] ?: [0]);

        $commitAttempted = false;
        try {
            $this->pdo->beginTransaction();
            // runWave3 không tạo các row này. booking_access_tokens là CASCADE nên sẽ bị
            // xóa âm thầm; các bảng RESTRICT cũng được kiểm để fail trước khi có DML.
            $foreignRefs = [
                'booking_access_tokens' => "SELECT COUNT(*) FROM booking_access_tokens WHERE booking_id IN ({$bookings})",
                'payment_transactions' => "SELECT COUNT(*) FROM payment_transactions WHERE booking_id IN ({$bookings})",
                'tickets' => "SELECT COUNT(*) FROM tickets WHERE booking_id IN ({$bookings})",
                'showtime_seats' => "SELECT COUNT(*) FROM showtime_seats
                                      WHERE booking_id IN ({$bookings}) OR hold_id IN ({$holds})",
                'bookings ngoài fixture' => "SELECT COUNT(*) FROM bookings
                                              WHERE hold_id IN ({$holds}) AND id NOT IN ({$bookings})",
                'booking_concessions ngoài fixture' => "SELECT COUNT(*) FROM booking_concessions
                                                         WHERE concession_id IN ({$concessions})
                                                           AND booking_id NOT IN ({$bookings})",
            ];
            foreach ($foreignRefs as $label => $sql) {
                if ((int) $this->pdo->query($sql)->fetchColumn() !== 0) {
                    throw new RuntimeException("có row {$label} ngoài fixture tham chiếu tới fixture đợt 3");
                }
            }

            // Con trước: booking_concessions, booking_items.
            $this->pdo->exec("DELETE FROM booking_concessions WHERE booking_id IN ({$bookings})");
            $this->pdo->exec("DELETE FROM booking_items WHERE booking_id IN ({$bookings})");
            $this->pdo->exec("DELETE FROM bookings WHERE id IN ({$bookings})");
            $this->pdo->exec("DELETE FROM seat_holds WHERE id IN ({$holds})");
            $this->pdo->exec("DELETE FROM concessions WHERE id IN ({$concessions})");

            $commitAttempted = true;
            if ($this->pdo->commit() !== true || $this->pdo->inTransaction()) {
                throw new RuntimeException('commit() không xác nhận được.');
            }
        } catch (Throwable $e) {
            return $this->describeCleanupFailure($e, $commitAttempted);
        }
        return null;
    }

    /**
     * Ghi lại lỗi cleanup. Chỉ chặn DML tiếp theo khi trạng thái không xác định: commit đã gửi
     * (không rollback/retry) hoặc rollback không được xác nhận. Rollback xác nhận thì vẫn dọn tiếp được.
     */
    private function describeCleanupFailure(Throwable $e, bool $commitAttempted): string
    {
        $message = get_class($e) . ': ' . $e->getMessage();
        if ($commitAttempted) {
            $this->cleanupBlocked = true;
            return $message . ' | kết quả commit không xác định, không rollback/retry';
        }
        $rollbackError = $this->rollbackIfOpen();
        if ($rollbackError !== null) {
            $this->cleanupBlocked = true;
            return $message . ' | rollback: ' . $rollbackError;
        }
        return $message . ' | đã rollback';
    }

    private function rollbackIfOpen(): ?string
    {
        try {
            if (!$this->pdo->inTransaction()) {
                return null;
            }
            if ($this->pdo->rollBack() !== true) {
                return 'rollBack() trả về false.';
            }
            return $this->pdo->inTransaction() ? 'Transaction vẫn mở sau rollBack().' : null;
        } catch (Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
    }

    private function describeControl(): string
    {
        if ($this->controlHoldId === null) {
            return '';
        }
        return sprintf(
            '; ghế control showtime_seats (%d,%d) hold_id=%d',
            $this->controlShowtimeId,
            $this->controlSeatId,
            $this->controlHoldId
        );
    }

    /**
     * @param array<string,array<string,mixed>> $before
     * @param array<string,array<string,mixed>> $after
     */
    private function describeInventoryDiff(array $before, array $after): string
    {
        $changes = [];
        foreach ($before as $key => $row) {
            if (!array_key_exists($key, $after)) {
                $changes[] = "{$key} bị xóa";
            } elseif ($after[$key] !== $row) {
                $changes[] = "{$key} " . json_encode($row) . ' → ' . json_encode($after[$key]);
            }
        }
        foreach (array_keys(array_diff_key($after, $before)) as $key) {
            $changes[] = "{$key} mới";
        }
        return implode('; ', array_slice($changes, 0, 10)) . (count($changes) > 10 ? '; …' : '');
    }

    /** @return array<string,array<string,mixed>> */
    private function snapshotInventory(): array
    {
        $rows = $this->pdo->query(
            'SELECT showtime_id, seat_id, status, hold_id, booking_id, expires_at, version, updated_at
               FROM showtime_seats
              ORDER BY showtime_id, seat_id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[$row['showtime_id'] . ':' . $row['seat_id']] = $row;
        }
        return $out;
    }

    private function runSeedWave3(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking_test',
            'dev'
        );
        // Runner không kiểm giá trị trả về của commit(); ít nhất không để assertion đọc dữ liệu
        // chưa commit. Kiểm này không chứng minh được commit đã thành công trên server.
        if ($this->pdo->inTransaction()) {
            $rollbackError = $this->rollbackIfOpen();
            if ($rollbackError !== null) {
                $this->cleanupBlocked = true;
            }
            $this->fail(sprintf(
                'runWave3() trả %d nhưng transaction vẫn mở (%s)%s.',
                $rc,
                $rollbackError ?? 'đã rollback',
                $this->describeControl()
            ));
        }
        $this->assertSame(0, $rc, 'runWave3() phải trả 0 khi thành công');
    }

    private function snapshotTableCounts(): array
    {
        $out = [];
        foreach (['concessions', 'seat_holds', 'bookings', 'booking_items', 'booking_concessions',
                  'showtimes', 'price_rules', 'showtime_seats',
                  'cinemas', 'rooms', 'seats', 'movies', 'genres', 'roles', 'seat_types'] as $t) {
            $out[$t] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
        }
        return $out;
    }

    private function captureIds(): void
    {
        $this->concessionIds = array_map(
            'intval',
            $this->pdo->query("SELECT id FROM concessions WHERE sku LIKE 'w3fix-%'")
                ->fetchAll(PDO::FETCH_COLUMN)
        );
        $this->seatHoldIds = array_map(
            'intval',
            $this->pdo->query("SELECT id FROM seat_holds WHERE public_code LIKE 'w3fix-%'")
                ->fetchAll(PDO::FETCH_COLUMN)
        );
        $this->bookingIds = array_map(
            'intval',
            $this->pdo->query("SELECT id FROM bookings WHERE public_code LIKE 'w3fix-%'")
                ->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    // =================================================================
    // 1. Concessions
    // =================================================================
    public function testTwoConcessionsSeededWithFixturePrices(): void
    {
        $this->runSeedWave3();
        $this->captureIds();
        $this->assertCount(2, $this->concessionIds, 'Phải có 2 concession fixture');

        $rows = $this->pdo->query(
            "SELECT id, sku, name, price_vnd FROM concessions WHERE id IN ("
            . implode(',', $this->concessionIds) . ") ORDER BY sku"
        )->fetchAll(PDO::FETCH_ASSOC);

        $bySku = [];
        foreach ($rows as $r) {
            $bySku[$r['sku']] = $r;
        }
        $this->assertSame(45000, (int) ($bySku['w3fix-bap']['price_vnd'] ?? 0));
        $this->assertSame('Bắp rang bơ', $bySku['w3fix-bap']['name'] ?? null);
        $this->assertSame(25000, (int) ($bySku['w3fix-pepsi']['price_vnd'] ?? 0));
        $this->assertSame('Pepsi 500ml', $bySku['w3fix-pepsi']['name'] ?? null);
    }

    // =================================================================
    // 2. seat_holds
    // =================================================================
    public function testTwoSeatHoldsSeededAllNullSession(): void
    {
        $this->runSeedWave3();
        $this->captureIds();
        $this->assertCount(2, $this->seatHoldIds, 'Phải có 2 seat_hold fixture');

        $rows = $this->pdo->query(
            "SELECT id, public_code, session_id, status, expires_at, hard_expires_at "
            . "FROM seat_holds WHERE id IN ("
            . implode(',', $this->seatHoldIds) . ") ORDER BY public_code"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $r) {
            $this->assertNull($r['session_id'], "session_id phải NULL (theo chốt)");
            $this->assertSame('active', $r['status']);
            $this->assertLessThanOrEqual(
                $r['hard_expires_at'],
                $r['expires_at'],
                "expires_at phải <= hard_expires_at"
            );
        }
    }

    // =================================================================
    // 3. bookings — 2 booking cùng user_id=NULL, session_id=NULL
    // =================================================================
    public function testTwoBookingsSeededAllNullUserAndSession(): void
    {
        $this->runSeedWave3();
        $this->captureIds();
        $this->assertCount(2, $this->bookingIds, 'Phải có 2 booking fixture');

        $rows = $this->pdo->query(
            "SELECT id, public_code, user_id, session_id, status, currency, "
            . "subtotal_vnd, discount_vnd, total_vnd "
            . "FROM bookings WHERE id IN ("
            . implode(',', $this->bookingIds) . ") ORDER BY public_code"
        )->fetchAll(PDO::FETCH_ASSOC);

        $byCode = [];
        foreach ($rows as $r) {
            $byCode[$r['public_code']] = $r;
        }

        $bk1 = $byCode['w3fix-bk-1'] ?? null;
        $bk2 = $byCode['w3fix-bk-2'] ?? null;
        $this->assertNotNull($bk1, 'w3fix-bk-1 phải tồn tại');
        $this->assertNotNull($bk2, 'w3fix-bk-2 phải tồn tại');

        // Cả 2 booking: user_id=NULL, session_id=NULL (theo chốt fixture).
        $this->assertNull($bk1['user_id'], 'bk1: user_id NULL');
        $this->assertNull($bk1['session_id'], 'bk1: session_id NULL');
        $this->assertNull($bk2['user_id'], 'bk2: user_id NULL');
        $this->assertNull($bk2['session_id'], 'bk2: session_id NULL');

        $this->assertSame('pending_payment', $bk1['status']);
        $this->assertSame('pending_payment', $bk2['status']);
        $this->assertSame('VND', $bk1['currency']);
        $this->assertSame('VND', $bk2['currency']);

        // Tổng tiền theo công thức total = subtotal - discount.
        $this->assertSame(100000, (int) $bk1['subtotal_vnd']);
        $this->assertSame(0,      (int) $bk1['discount_vnd']);
        $this->assertSame(100000, (int) $bk1['total_vnd']);
        $this->assertSame(120000, (int) $bk2['subtotal_vnd']);
        $this->assertSame(20000,  (int) $bk2['discount_vnd']);
        $this->assertSame(100000, (int) $bk2['total_vnd']);
    }

    // =================================================================
    // 4. booking_items — mỗi booking 1 seat
    // =================================================================
    public function testTwoBookingItemsSeededOneSeatPerBooking(): void
    {
        $this->runSeedWave3();
        $this->captureIds();

        foreach ($this->bookingIds as $bkId) {
            $n = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM booking_items WHERE booking_id = {$bkId}"
            )->fetchColumn();
            $this->assertSame(1, $n, "booking_id={$bkId}: đúng 1 booking_item");
        }

        // Khác seat_id giữa 2 booking_items.
        $seatIds = $this->pdo->query(
            "SELECT DISTINCT seat_id FROM booking_items WHERE booking_id IN ("
            . implode(',', $this->bookingIds) . ")"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $seatIds, '2 booking_item ứng với 2 seat_id khác nhau');

        // unit_price_vnd == final_price_vnd (discount_vnd = 0).
        $rows = $this->pdo->query(
            "SELECT unit_price_vnd, discount_vnd, final_price_vnd "
            . "FROM booking_items WHERE booking_id IN ("
            . implode(',', $this->bookingIds) . ")"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $this->assertSame(
                (int) $r['unit_price_vnd'] - (int) $r['discount_vnd'],
                (int) $r['final_price_vnd'],
                'final = unit - discount'
            );
        }
    }

    // =================================================================
    // 5. booking_concessions — gắn vào booking 1
    // =================================================================
    public function testTwoBookingConcessionsAttachedToBookingOne(): void
    {
        $this->runSeedWave3();
        $this->captureIds();

        $this->bookingIds = array_values($this->bookingIds);
        $booking1Id = $this->bookingIds[0] ?? null;
        $booking2Id = $this->bookingIds[1] ?? null;
        $this->assertNotNull($booking1Id, 'cần ≥1 booking');

        $rows = $this->pdo->query(
            "SELECT bc.booking_id, bc.sku_snapshot, bc.quantity, "
            . "bc.unit_price_vnd, bc.line_total_vnd "
            . "FROM booking_concessions bc "
            . "WHERE bc.booking_id IN ("
            . implode(',', $this->bookingIds) . ") ORDER BY bc.sku_snapshot"
        )->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(2, $rows, '2 booking_concessions (1 mỗi sku)');

        foreach ($rows as $r) {
            $this->assertSame($booking1Id, (int) $r['booking_id'],
                'chỉ gắn vào booking 1');
            // line_total = qty * unit.
            $this->assertSame(
                (int) $r['quantity'] * (int) $r['unit_price_vnd'],
                (int) $r['line_total_vnd'],
                'line_total = qty * unit'
            );
        }
        // booking 2 không có concession.
        $n2 = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM booking_concessions WHERE booking_id = {$booking2Id}"
        )->fetchColumn();
        $this->assertSame(0, $n2, 'booking 2 không có booking_concessions');
    }

    // =================================================================
    // 6. Idempotency
    // =================================================================
    public function testIdempotentSecondRunDoesNotIncreaseCounts(): void
    {
        $this->runSeedWave3();
        $first = $this->snapshotTableCounts();
        $this->captureIds();

        $this->runSeedWave3();
        $second = $this->snapshotTableCounts();

        foreach (['concessions', 'seat_holds', 'bookings',
                  'booking_items', 'booking_concessions'] as $t) {
            $this->assertSame(
                $first[$t] ?? 0,
                $second[$t] ?? 0,
                "Bảng {$t}: chạy seed 2 lần liên tiếp phải có cùng số bản ghi (idempotent)"
            );
        }
    }

    // =================================================================
    // 7. Guardrail (4 ca)
    // =================================================================
    public function testRunnerRefusesInvalidAppEnvDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking_test',
            'staging'
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 với env=staging');
    }

    public function testRunnerRefusesEmptyAppEnvDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking_test',
            ''
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 với env=""');
    }

    public function testRunnerRefusesForbiddenDbNameDirectly(): void
    {
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $this->pdo,
            'cinema_booking',
            'dev'
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 với db=cinema_booking');
    }

    public function testRunnerRefusesWrongActualDatabaseOnPdo(): void
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $pdo = new PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        $rc = \CinemaBooking\Seed\runWave3(
            $pdo,
            'cinema_booking_test',
            'dev'
        );
        $this->assertSame(1, $rc, 'runWave3() phải trả 1 khi DATABASE() không khớp');
    }
}
