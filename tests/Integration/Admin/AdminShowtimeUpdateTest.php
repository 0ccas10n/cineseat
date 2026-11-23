<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Kiểm tra lát dọc sửa lịch suất draft qua route admin thật trên MySQL verify cô lập.
 */
final class AdminShowtimeUpdateTest extends TestCase
{
    use AuthFixtureTrait;

    private const PATH = '/api/admin/showtimes/update';
    private const DETAIL_PATH = '/api/admin/showtimes/detail';
    private const UNSET = '__unset__';

    /**
     * Hợp đồng round-trip DATETIME(6) giữa form sửa và API. Harness jsdom
     * `storage/logs/jsdom/admin-showtimes.harness.mjs` đọc các hằng `UI_ROUNDTRIP_*` từ chính file này,
     * nạp ba mốc gốc vào detail giả và kiểm payload JS sinh ra đúng bằng các chuỗi dưới đây;
     * test PHP gửi đúng các chuỗi đó qua route thật. Đổi giá trị ở đây là đổi cả hai phía.
     * `EDITED_STARTS_AT` là giá trị JS gửi khi người dùng nhập `2031-03-10T20:00` (giờ VN).
     */
    private const UI_ROUNDTRIP_STARTS_AT = '2031-03-10T12:30:15.123456Z';
    private const UI_ROUNDTRIP_SALES_OPEN_AT = '2031-03-08T01:00:00.654321Z';
    private const UI_ROUNDTRIP_SALES_CLOSE_AT = '2031-03-10T11:59:59.000001Z';
    private const UI_ROUNDTRIP_EDITED_STARTS_AT = '2031-03-10T13:00:00.000Z';

    /** Bảng nghiệp vụ so toàn row (kể cả timestamp), khóa sắp xếp là PK/composite PK. */
    private const BUSINESS_TABLES = [
        'cinemas' => 'id',
        'rooms' => 'id',
        'seat_types' => 'id',
        'seats' => 'id',
        'movies' => 'id',
        'showtimes' => 'id',
        'price_rules' => 'id',
        'showtime_seats' => 'showtime_id, seat_id',
        'seat_holds' => 'id',
        'bookings' => 'id',
        'booking_items' => 'id',
    ];

    /**
     * Bảng auth chỉ so ở baseline setUp ↔ tearDown: trong lúc test, middleware được phép
     * làm mới chính session fixture.
     */
    private const AUTH_TABLES = [
        'users' => 'id',
        'user_roles' => 'user_id, role_id',
        'user_sessions' => 'id',
    ];

    /**
     * Advisory lock dùng chung cho mọi test fixture-DML trên verify DB này. Chỉ loại trừ
     * lẫn nhau giữa các test cùng protocol; không chặn writer không gọi GET_LOCK.
     */
    private const LOCK_NAME = 'cinema_booking_test:fixture-dml';
    private const LOCK_TIMEOUT_SECONDS = 10;
    private const TEST_SCHEMA = 'cinema_booking_test';

    private Database $database;
    /** @var array<string,mixed> */
    private array $appConfig;
    /** @var array<string,list<int>> */
    private array $ids = [];
    /** @var array<string,list<array<string,mixed>>> */
    private array $baseline = [];
    private bool $lockHeld = false;
    private bool $identityVerified = false;
    /** Khác null ⇒ không còn an toàn để chạy DML cleanup trên connection này. */
    private ?string $cleanupBlocked = null;

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        // Lock giữ trên CHÍNH connection làm fixture DML, dispatch và cleanup, tới cuối tearDown.
        $this->acquireExclusiveLock();
        $this->assertNoForeignActiveSessions();
        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        // Baseline chụp sau khi có lock và trước mọi fixture DML.
        $this->baseline = $this->baselineRows();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->lockHeld) {
            return;
        }

        $errors = [];
        $blocked = $this->cleanupBlocked;
        if ($blocked !== null) {
            $errors[] = 'BLOCKED: ' . $blocked . ' (đã bỏ qua auth cleanup, fixture DELETE và baseline)';
        } else {
            // DELETE trên transaction chưa xác định có thể mất khi connection đóng, nên chặn mọi stage phía sau.
            try {
                $pdo = $this->authPdo();
                if ($pdo->inTransaction() && $pdo->rollBack() !== true) {
                    throw new RuntimeException('rollBack() trả về false.');
                }
                if ($pdo->inTransaction()) {
                    throw new RuntimeException('Transaction vẫn mở sau rollBack().');
                }
            } catch (Throwable $e) {
                $blocked = 'rollback: ' . get_class($e) . ': ' . $e->getMessage();
                $errors[] = $blocked . ' (đã bỏ qua auth cleanup, fixture DELETE và baseline)';
            }
        }

        if ($blocked === null && $this->identityVerified) {
            $stages = ['auth' => fn () => $this->cleanupTracked()];
            foreach (['seat_holds', 'showtimes', 'rooms', 'movies', 'cinemas'] as $table) {
                $stages[$table] = fn () => $this->deleteTracked($table);
            }
            $stages['baseline'] = fn () => $this->assertSame(
                $this->baseline,
                $this->baselineRows(),
                'Cleanup phải giữ nguyên toàn bộ row có sẵn.'
            );

            foreach ($stages as $name => $stage) {
                try {
                    $stage();
                } catch (Throwable $e) {
                    $errors[] = $name . ': ' . get_class($e) . ': ' . $e->getMessage();
                }
            }
        }

        // Khi cleanup lỗi, không chủ động nhả advisory lock và tearDown báo thất bại. Lock chỉ còn hiệu lực
        // khi session sở hữu còn sống; điều này không chứng minh DB sạch hoặc runner khác tiếp tục bị cô lập
        // sau khi session đóng.
        if ($blocked === null && $errors === []) {
            try {
                $this->releaseExclusiveLock();
            } catch (Throwable $e) {
                $errors[] = 'release lock: ' . get_class($e) . ': ' . $e->getMessage();
            }
        } else {
            $errors[] = 'Giữ advisory lock tới khi connection đóng vì cleanup bị chặn hoặc chưa xác nhận sạch.';
        }

        if ($errors !== []) {
            $message = 'Cleanup chưa hoàn tất: ' . implode(' | ', $errors);
            // Lỗi của test có thể che lỗi tearDown trong báo cáo PHPUnit, nên ghi log thêm.
            error_log('[AdminShowtimeUpdateTest] ' . $message);
            $this->fail($message);
        }
    }

    public function testAdminUpdatesDraftShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $startsAt = $fixture['now']->modify('+5 days')->setTime(12, 0, 0, 250000);
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->payload($fixture, [
            'starts_at' => $this->rfc3339($startsAt),
            'sales_open_at' => $this->rfc3339($startsAt->modify('-1 day')),
            'sales_close_at' => $this->rfc3339($startsAt->modify('-30 minutes')),
            'format' => 'IMAX',
            'language' => 'en',
            'cleanup_minutes' => '20',
        ]), $auth));

        $row = $this->showtimeRow($fixture['showtimeId']);
        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'updated',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'draft',
            'updated_at' => $this->isoToken($row['updated_at']),
        ]);
        $this->assertSame($this->at($startsAt), $row['starts_at']);
        $this->assertSame($this->at($startsAt->modify('+140 minutes')), $row['occupied_until']);
        $this->assertSame('IMAX', $row['format']);
        $this->assertSame('en', $row['language']);
        $this->assertSame('draft', $row['status']);
        $this->assertTrue($row['updated_at'] > $fixture['token']);
        // Ngoài row suất đích, mọi row nghiệp vụ (kể cả inventory/hold/booking/giá) giữ nguyên.
        $this->assertSame(
            $this->withoutShowtime($beforeRows, $fixture['showtimeId']),
            $this->withoutShowtime($this->businessRows(), $fixture['showtimeId'])
        );
    }

    public function testDetailTokenRoundTripsAndReplayingItIsStale(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $detail = $this->dispatch(Request::forTest(
            'GET',
            self::DETAIL_PATH,
            ['showtime_id' => (string) $fixture['showtimeId']],
            cookies: ['cinema_session' => $auth['secret']]
        ));
        $this->assertSame(200, $detail->getStatus());
        $token = json_decode($detail->getBody(), true, 512, JSON_THROW_ON_ERROR)['showtime']['updated_at'];
        $this->assertSame($this->isoToken($fixture['token']), $token);

        $first = $this->dispatch($this->request($this->payload($fixture, ['expected_updated_at' => $token]), $auth));
        $this->assertSame(200, $first->getStatus());
        $afterFirst = $this->showtimeRow($fixture['showtimeId']);

        // Admin thứ hai vẫn cầm token cũ của detail.
        $startsAt = $fixture['now']->modify('+7 days');
        $second = $this->dispatch($this->request($this->payload($fixture, [
            'expected_updated_at' => $token,
            'starts_at' => $this->rfc3339($startsAt),
            'sales_open_at' => $this->rfc3339($startsAt->modify('-2 days')),
            'sales_close_at' => $this->rfc3339($startsAt->modify('-1 hour')),
        ]), $auth));

        $this->assertJsonResponse($second, 409, ['ok' => false, 'error' => 'stale_showtime']);
        $this->assertSame($afterFirst, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testNoOpReturnsUnchangedWithSameToken(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->showtimeRow($fixture['showtimeId']);
        $utc = new DateTimeZone('UTC');

        $response = $this->dispatch($this->request($this->payload($fixture, [
            'starts_at' => $this->rfc3339(new DateTimeImmutable($before['starts_at'], $utc)),
            'sales_open_at' => $this->rfc3339(new DateTimeImmutable($before['sales_open_at'], $utc)),
            'sales_close_at' => $this->rfc3339(new DateTimeImmutable($before['sales_close_at'], $utc)),
        ]), $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'unchanged',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'draft',
            'updated_at' => $this->isoToken($fixture['token']),
        ]);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testUiRoundTripUnchangedSubmitIsNoOp(): void
    {
        $fixture = $this->makeDraftFixture();
        $this->applyUiRoundTripSchedule($fixture);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->showtimeRow($fixture['showtimeId']);
        // Fixture phải thật sự có microsecond khác 0, nếu không test không phân biệt được lỗi cắt.
        $this->assertSame(
            ['2031-03-10 12:30:15.123456', '2031-03-08 01:00:00.654321', '2031-03-10 11:59:59.000001'],
            [$before['starts_at'], $before['sales_open_at'], $before['sales_close_at']]
        );
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->uiRoundTripPayload($fixture), $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'unchanged',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'draft',
            'updated_at' => $this->isoToken($fixture['token']),
        ]);
        $this->assertSame($before, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeRows, $this->businessRows());
    }

    public function testUiRoundTripNonTimeEditKeepsTimestamps(): void
    {
        $fixture = $this->makeDraftFixture();
        $this->applyUiRoundTripSchedule($fixture);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->showtimeRow($fixture['showtimeId']);
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->uiRoundTripPayload($fixture, [
            'format' => 'IMAX',
            'language' => 'en',
            'cleanup_minutes' => '20',
        ]), $auth));

        $row = $this->showtimeRow($fixture['showtimeId']);
        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'updated',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'draft',
            'updated_at' => $this->isoToken($row['updated_at']),
        ]);
        $this->assertTrue($row['updated_at'] > $fixture['token']);
        // Chỉ trường đã sửa và `occupied_until` (suy ra từ cleanup) đổi; giờ còn nguyên microsecond.
        $endsAt = $this->contractMoment(self::UI_ROUNDTRIP_STARTS_AT)->modify('+120 minutes');
        $this->assertSame(
            ['format' => 'IMAX', 'language' => 'en', 'cleanup_minutes' => 20,
                'occupied_until' => $this->at($endsAt->modify('+20 minutes'))],
            ['format' => $row['format'], 'language' => $row['language'],
                'cleanup_minutes' => (int) $row['cleanup_minutes'], 'occupied_until' => $row['occupied_until']]
        );
        $changed = array_flip(['format', 'language', 'cleanup_minutes', 'occupied_until', 'updated_at']);
        $this->assertSame(array_diff_key($before, $changed), array_diff_key($row, $changed));
        $this->assertSame(
            $this->withoutShowtime($beforeRows, $fixture['showtimeId']),
            $this->withoutShowtime($this->businessRows(), $fixture['showtimeId'])
        );
    }

    public function testUiRoundTripSingleTimestampEditKeepsOtherTimestamps(): void
    {
        $fixture = $this->makeDraftFixture();
        $this->applyUiRoundTripSchedule($fixture);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->showtimeRow($fixture['showtimeId']);
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->uiRoundTripPayload($fixture, [
            'starts_at' => self::UI_ROUNDTRIP_EDITED_STARTS_AT,
        ]), $auth));

        $row = $this->showtimeRow($fixture['showtimeId']);
        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'updated',
            'showtime_id' => $fixture['showtimeId'],
            'status' => 'draft',
            'updated_at' => $this->isoToken($row['updated_at']),
        ]);
        $this->assertSame(
            ['starts_at' => '2031-03-10 13:00:00.000000', 'ends_at' => '2031-03-10 15:00:00.000000',
                'occupied_until' => '2031-03-10 15:15:00.000000'],
            ['starts_at' => $row['starts_at'], 'ends_at' => $row['ends_at'], 'occupied_until' => $row['occupied_until']]
        );
        // Hai mốc bán vé không sửa phải còn nguyên microsecond; mọi cột khác cũng không đổi.
        $changed = array_flip(['starts_at', 'ends_at', 'occupied_until', 'updated_at']);
        $this->assertSame(array_diff_key($before, $changed), array_diff_key($row, $changed));
        $this->assertSame(
            $this->withoutShowtime($beforeRows, $fixture['showtimeId']),
            $this->withoutShowtime($this->businessRows(), $fixture['showtimeId'])
        );
    }

    public function testGuestCannotUpdateShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeRows = $this->businessRows();

        $response = $this->dispatch(Request::forTest('POST', self::PATH, post: $this->payload($fixture)));

        $this->assertJsonResponse($response, 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeRows, $this->businessRows());
    }

    public function testCustomerCannotUpdateShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('customer');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->payload($fixture), $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'forbidden']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeRows, $this->businessRows());
    }

    public function testAdminWithInvalidCsrfCannotUpdateShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        // Cùng định dạng hợp lệ nhưng chắc chắn khác token thật, để ca này không dừng ở bước kiểm tra định dạng.
        $auth['token'] = str_repeat($auth['token'][0] === 'a' ? 'b' : 'a', 32);
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->payload($fixture), $auth));

        $this->assertJsonResponse($response, 403, ['ok' => false, 'error' => 'invalid_csrf']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeRows, $this->businessRows());
    }

    /** @dataProvider immutableFieldProvider */
    public function testImmutableFieldIsRejectedWithoutChangingData(string $field): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);

        $response = $this->dispatch($this->request($this->payload($fixture, [$field => '1']), $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
    }

    /** @return array<string,array{0:string}> */
    public static function immutableFieldProvider(): array
    {
        $fields = [
            'id', 'movie_id', 'room_id', 'status', 'movie_title_snapshot', 'duration_minutes_snapshot',
            'layout_version', 'created_at', 'updated_at', 'ends_at', 'occupied_until',
        ];

        return array_combine($fields, array_map(static fn (string $field): array => [$field], $fields));
    }

    /** @dataProvider invalidPayloadProvider */
    public function testInvalidPayloadReturns422WithoutChangingData(string $field, mixed $value): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $payload = $this->payload($fixture);
        if ($value === self::UNSET) {
            unset($payload[$field]);
        } else {
            $payload[$field] = $value;
        }

        $response = $this->dispatch($this->request($payload, $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
    }

    /** @return array<string,array{0:string,1:mixed}> */
    public static function invalidPayloadProvider(): array
    {
        return [
            'missing token' => ['expected_updated_at', self::UNSET],
            'token in DB form' => ['expected_updated_at', '2026-01-01 00:00:00.000000'],
            'token without fraction' => ['expected_updated_at', '2026-01-01T00:00:00Z'],
            'token with short fraction' => ['expected_updated_at', '2026-01-01T00:00:00.5Z'],
            'token with offset' => ['expected_updated_at', '2026-01-01T00:00:00.000000+00:00'],
            'token impossible date' => ['expected_updated_at', '2026-02-30T00:00:00.000000Z'],
            'token array' => ['expected_updated_at', ['2026-01-01T00:00:00.000000Z']],
            'starts_at without offset' => ['starts_at', '2030-01-01T10:00:00'],
            'starts_at array' => ['starts_at', ['2030-01-01T10:00:00Z']],
            'missing sales_close_at' => ['sales_close_at', self::UNSET],
            'cleanup decimal' => ['cleanup_minutes', '1.5'],
            'cleanup leading space' => ['cleanup_minutes', ' 15'],
            'format array' => ['format', ['2D']],
            'missing language' => ['language', self::UNSET],
            'showtime_id leading zero' => ['showtime_id', '01'],
            'missing showtime_id' => ['showtime_id', self::UNSET],
        ];
    }

    public function testBusinessValidationReturns422InvalidShowtime(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $startsAt = $fixture['now']->modify('+4 days');

        $response = $this->dispatch($this->request($this->payload($fixture, [
            'sales_close_at' => $this->rfc3339($startsAt->modify('+1 minute')),
        ]), $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_showtime']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testUnknownShowtimeReturns404(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->payload($fixture, [
            'showtime_id' => (string) PHP_INT_MAX,
        ]), $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'showtime_not_found']);
        $this->assertSame($beforeRows, $this->businessRows());
    }

    public function testStaleTokenReturns409(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);

        $response = $this->dispatch($this->request($this->payload($fixture, [
            'expected_updated_at' => '2000-01-01T00:00:00.000000Z',
        ]), $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'stale_showtime']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testOpenShowtimeReturns409NotEditable(): void
    {
        $fixture = $this->makeDraftFixture('open');
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);

        $response = $this->dispatch($this->request($this->payload($fixture), $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'showtime_not_editable']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testDraftWithSeatHoldReturns409Inconsistent(): void
    {
        $fixture = $this->makeDraftFixture();
        $expiresAt = $this->at($fixture['now']->modify('+10 minutes'));
        $this->authPdo()->prepare(
            "INSERT INTO seat_holds (public_code, showtime_id, status, expires_at, hard_expires_at,
                                     created_at, updated_at)
             VALUES (?, ?, 'released', ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['admin-upd-h-' . bin2hex(random_bytes(6)), $fixture['showtimeId'], $expiresAt, $expiresAt]);
        $this->trackId('seat_holds');
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $beforeRows = $this->businessRows();

        $response = $this->dispatch($this->request($this->payload($fixture), $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'inconsistent_showtime_state']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
        $this->assertSame($beforeRows, $this->businessRows());
    }

    public function testOverlappingScheduleReturns409RoomBusy(): void
    {
        $fixture = $this->makeDraftFixture();
        $otherStart = $fixture['now']->modify('+6 days');
        $this->insertShowtime($fixture['roomId'], $fixture['movieId'], $otherStart, 'draft', $fixture['token']);
        $auth = $this->authenticatedFixture('admin');
        $beforeRow = $this->showtimeRow($fixture['showtimeId']);
        $startsAt = $otherStart->modify('-60 minutes');

        $response = $this->dispatch($this->request($this->payload($fixture, [
            'starts_at' => $this->rfc3339($startsAt),
            'sales_open_at' => $this->rfc3339($startsAt->modify('-2 days')),
            'sales_close_at' => $this->rfc3339($startsAt->modify('-1 hour')),
        ]), $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'room_busy']);
        $this->assertSame($beforeRow, $this->showtimeRow($fixture['showtimeId']));
    }

    public function testCommitOutcomeUnknownReturns503WithShowtimeIdWithoutRetrying(): void
    {
        $fixture = $this->makeDraftFixture();
        $auth = $this->authenticatedFixture('admin');
        $ackLost = new AdminShowtimeUpdateCommitSucceedsThenLosesAckPdo($this->databaseDsn());
        $payload = $this->payload($fixture);

        $response = $this->withCoordinatorLock(
            fn (): Response => $this->dispatch($this->request($payload, $auth), new Database(null, $ackLost))
        );

        $this->assertJsonResponse($response, 503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'showtime_id' => $fixture['showtimeId'],
        ]);
        $this->assertSame(1, $ackLost->commitAttempts);
        $this->assertTrue($ackLost->realCommitSucceeded);
        $this->assertSame(
            $this->at(new DateTimeImmutable($payload['starts_at'])),
            $this->showtimeRow($fixture['showtimeId'])['starts_at']
        );
        $this->assertStringNotContainsString(
            AdminShowtimeUpdateCommitSucceedsThenLosesAckPdo::MESSAGE_MARKER,
            $response->getBody()
        );
        $this->assertStringNotContainsString('commit_error', $response->getBody());
    }

    /**
     * Suất chưa có inventory: chỉ cần cinema, room, movie và showtime; `updated_at` ghi tường minh làm token.
     *
     * @return array{roomId:int,movieId:int,showtimeId:int,token:string,now:DateTimeImmutable}
     */
    private function makeDraftFixture(string $status = 'draft'): array
    {
        $tag = bin2hex(random_bytes(6));
        $pdo = $this->authPdo();

        $pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['admin-upd-c-' . $tag, 'Admin Update Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->trackId('cinemas');

        $pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, 'admin-upd-r-' . $tag, 'Room ' . $tag]);
        $roomId = $this->trackId('rooms');

        $pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, "published")'
        )->execute(['admin-upd-m-' . $tag, 'Phim ' . $tag]);
        $movieId = $this->trackId('movies');

        $now = new DateTimeImmutable(
            (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),
            new DateTimeZone('UTC')
        );
        $token = $this->at($now);
        $showtimeId = $this->insertShowtime($roomId, $movieId, $now->modify('+3 days'), $status, $token);

        return compact('roomId', 'movieId', 'showtimeId', 'token', 'now');
    }

    /** Suất 120 phút, dọn 15 phút. */
    private function insertShowtime(
        int $roomId,
        int $movieId,
        DateTimeImmutable $startsAt,
        string $status,
        string $updatedAt
    ): int {
        $endsAt = $startsAt->modify('+2 hours');
        $this->authPdo()->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, 1, "2D", "vi", ?, ?, ?)'
        )->execute([
            $movieId,
            $roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+15 minutes')),
            $this->at($startsAt->modify('-2 days')),
            $this->at($startsAt->modify('-1 hour')),
            'Phim ' . bin2hex(random_bytes(6)),
            $status,
            $updatedAt,
            $updatedAt,
        ]);

        return $this->trackId('showtimes');
    }

    /**
     * Payload hợp lệ: lịch mới khác lịch fixture, token lấy từ fixture.
     *
     * @param array{showtimeId:int,token:string,now:DateTimeImmutable} $fixture
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function payload(array $fixture, array $overrides = []): array
    {
        $startsAt = $fixture['now']->modify('+4 days');

        return array_merge([
            'showtime_id' => (string) $fixture['showtimeId'],
            'expected_updated_at' => $this->isoToken($fixture['token']),
            'starts_at' => $this->rfc3339($startsAt),
            'sales_open_at' => $this->rfc3339($startsAt->modify('-2 days')),
            'sales_close_at' => $this->rfc3339($startsAt->modify('-1 hour')),
            'format' => '2D',
            'language' => 'vi',
            'cleanup_minutes' => '15',
        ], $overrides);
    }

    /**
     * Đặt lịch fixture đúng ba mốc hợp đồng UI (suất 120 phút, dọn 15 phút); giữ nguyên token.
     *
     * @param array{showtimeId:int,token:string} $fixture
     */
    private function applyUiRoundTripSchedule(array $fixture): void
    {
        $startsAt = $this->contractMoment(self::UI_ROUNDTRIP_STARTS_AT);
        $endsAt = $startsAt->modify('+120 minutes');
        // Gán `updated_at` tường minh để ON UPDATE không đổi token của fixture.
        $statement = $this->authPdo()->prepare(
            'UPDATE showtimes
             SET starts_at = ?, ends_at = ?, occupied_until = ?, sales_open_at = ?, sales_close_at = ?, updated_at = ?
             WHERE id = ?'
        );
        $statement->execute([
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+15 minutes')),
            $this->at($this->contractMoment(self::UI_ROUNDTRIP_SALES_OPEN_AT)),
            $this->at($this->contractMoment(self::UI_ROUNDTRIP_SALES_CLOSE_AT)),
            $fixture['token'],
            $fixture['showtimeId'],
        ]);
        $this->assertSame(1, $statement->rowCount());
    }

    /**
     * Payload đúng như form sửa gửi khi ba giờ còn nguyên giá trị điền sẵn (chuỗi UTC gốc).
     *
     * @param array{showtimeId:int,token:string,now:DateTimeImmutable} $fixture
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function uiRoundTripPayload(array $fixture, array $overrides = []): array
    {
        return $this->payload($fixture, array_merge([
            'starts_at' => self::UI_ROUNDTRIP_STARTS_AT,
            'sales_open_at' => self::UI_ROUNDTRIP_SALES_OPEN_AT,
            'sales_close_at' => self::UI_ROUNDTRIP_SALES_CLOSE_AT,
        ], $overrides));
    }

    private function contractMoment(string $value): DateTimeImmutable
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
    }

    /** Gửi giờ địa phương +07:00 có microsecond để kiểm chuẩn hoá UTC ở server. */
    private function rfc3339(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('+07:00'))->format('Y-m-d\TH:i:s.uP');
    }

    /** Token đúng dạng `updated_at` của detail. */
    private function isoToken(string $databaseValue): string
    {
        return str_replace(' ', 'T', $databaseValue) . 'Z';
    }

    private function trackId(string $table): int
    {
        $id = (int) $this->authPdo()->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function at(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** @param array{secret:string,token:string} $auth */
    private function request(array $payload, array $auth): Request
    {
        return Request::forTest(
            'POST',
            self::PATH,
            post: $payload + ['_csrf_token' => $auth['token']],
            cookies: ['cinema_session' => $auth['secret']]
        );
    }

    private function authenticatedFixture(string $roleCode): array
    {
        // seedUserFixture ghi users rồi user_roles mà không có transaction: nếu ném lỗi giữa chừng,
        // caller không nhận được ID để dọn. Transaction này để tearDown rollback phần đã ghi;
        // track trước commit để vẫn dọn được theo ID nếu commit mất ACK.
        $pdo = $this->authPdo();
        $pdo->beginTransaction();
        $userId = $this->seedUserFixture(
            'admin-update-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);
        if ($pdo->commit() !== true) {
            throw new RuntimeException('commit() trả về false khi seed user fixture.');
        }
        $context = new AppContext($this->appConfig, $this->database);
        $session = $context->sessionManager->createSession(
            $userId,
            Request::forTest('POST', self::PATH)
        );
        $this->trackSessionId($session['id']);

        return [
            'secret' => $session['secret'],
            'token' => $context->csrf->getOrCreateToken($session['id']),
        ];
    }

    private function dispatch(Request $request, ?Database $database = null): Response
    {
        $context = new AppContext($this->appConfig, $database ?? $this->database);
        $router = new Router();
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/legacy.php';
        $registerRoutes($router, $context);
        $response = $router->dispatch($request);
        $this->assertInstanceOf(Response::class, $response);

        return $context->attachSessionCookie($response);
    }

    private function assertJsonResponse(Response $response, int $status, array $expected): void
    {
        $this->assertSame($status, $response->getStatus());
        $this->assertSame(
            'application/json; charset=utf-8',
            $response->getHeaders()['Content-Type'] ?? null
        );
        $this->assertSame($expected, json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    private function showtimeRow(int $showtimeId): array
    {
        $stmt = $this->authPdo()->prepare(
            'SELECT id, movie_id, room_id, starts_at, ends_at, occupied_until,
                    sales_open_at, sales_close_at, movie_title_snapshot,
                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                    format, language, status, created_at, updated_at
             FROM showtimes
             WHERE id = ?'
        );
        $stmt->execute([$showtimeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return $row;
    }

    private function deleteTracked(string $table): void
    {
        $ids = $this->ids[$table] ?? [];
        if ($ids === []) {
            return;
        }
        $this->assertContains($table, ['seat_holds', 'showtimes', 'rooms', 'movies', 'cinemas']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->authPdo()->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})");
        $statement->execute($ids);
        $this->assertSame(count($ids), $statement->rowCount(), "Chỉ xóa đúng ID fixture của {$table}.");
    }

    /**
     * Toàn row bảng nghiệp vụ, sắp theo PK. Chỉ đọc row nên AUTO_INCREMENT tăng không tính là thay đổi.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function businessRows(): array
    {
        return $this->rowsOf(self::BUSINESS_TABLES);
    }

    /**
     * @param array<string,list<array<string,mixed>>> $rows
     * @return array<string,list<array<string,mixed>>>
     */
    private function withoutShowtime(array $rows, int $showtimeId): array
    {
        $rows['showtimes'] = array_values(array_filter(
            $rows['showtimes'],
            static fn (array $row): bool => (int) $row['id'] !== $showtimeId
        ));
        return $rows;
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function baselineRows(): array
    {
        return $this->rowsOf(self::BUSINESS_TABLES + self::AUTH_TABLES);
    }

    /**
     * @param array<string,string> $tables Tên bảng => cột ORDER BY.
     * @return array<string,list<array<string,mixed>>>
     */
    private function rowsOf(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table => $orderBy) {
            $rows[$table] = $this->authPdo()
                ->query("SELECT * FROM {$table} ORDER BY {$orderBy}")
                ->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    private function acquireExclusiveLock(): void
    {
        $statement = $this->authPdo()->prepare('SELECT GET_LOCK(?, ?)');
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

    private function assertLockHeldByThisConnection(): void
    {
        $statement = $this->authPdo()->prepare('SELECT IS_USED_LOCK(?) AS holder, CONNECTION_ID() AS me');
        $statement->execute([self::LOCK_NAME]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['holder'] === null || (string) $row['holder'] !== (string) $row['me']) {
            throw new RuntimeException('Advisory lock ' . self::LOCK_NAME . ' không do connection DML của test giữ.');
        }
    }

    private function releaseExclusiveLock(): void
    {
        $this->assertLockHeldByThisConnection();
        $statement = $this->authPdo()->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([self::LOCK_NAME]);
        $released = $statement->fetchColumn();
        if ($released === null || (string) $released !== '1') {
            throw new RuntimeException('RELEASE_LOCK = ' . var_export($released, true) . '.');
        }

        // GET_LOCK tái nhập được: sau RELEASE, connection này không được còn giữ lock.
        $check = $this->authPdo()->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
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
     * Pha DML trên PDO phụ (seam commit mất ACK). PDO chính vẫn là coordinator duy nhất giữ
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

    /**
     * Không có quyền PROCESS thì chỉ thấy session cùng account; session Sleep có thể là
     * connection còn mở của test trước trong cùng tiến trình PHPUnit nên không tính.
     */
    private function assertNoForeignActiveSessions(): void
    {
        $statement = $this->authPdo()->prepare(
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

    private function databaseDsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }
}

/** PDO seam trên connection riêng: commit thật rồi mô phỏng client mất ACK, không đổi production code. */
final class AdminShowtimeUpdateCommitSucceedsThenLosesAckPdo extends PDO
{
    public const MESSAGE_MARKER = 'admin showtime update simulated lost commit acknowledgement';

    public bool $realCommitSucceeded = false;
    public int $commitAttempts = 0;

    public function __construct(string $dsn)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    #[\ReturnTypeWillChange]
    public function commit(): bool
    {
        $this->commitAttempts++;
        parent::commit();
        $this->realCommitSucceeded = true;

        throw new PDOException(self::MESSAGE_MARKER);
    }
}
