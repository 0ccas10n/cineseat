<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestDatabase as Database;
use App\Tests\Support\TestRequest as Request;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `POST /api/admin/rooms` (tạo phòng + lưới ghế trong một transaction) qua route thật trên DB verify. */
final class AdminRoomCreateTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/api/admin/rooms';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminRoomCreateTest');
    }

    public function testGuestCustomerAndBadCsrfCannotCreate(): void
    {
        $cinemaId = $this->insertCinema();
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $cases = [
            'guest' => [$this->post(self::PATH, $this->createPayload($cinemaId), null), 401, 'unauthenticated'],
            'customer' => [$this->post(self::PATH, $this->createPayload($cinemaId), $customer), 403, 'forbidden'],
            'missing csrf' => [$this->post(self::PATH, $this->createPayload($cinemaId), $admin, ''), 403, 'invalid_csrf'],
            'wrong csrf' => [$this->post(self::PATH, $this->createPayload($cinemaId), $admin, 'not-the-token'), 403, 'invalid_csrf'],
            'csrf in query' => [
                Request::forTest(
                    'POST',
                    self::PATH,
                    query: ['_token' => $admin['token']],
                    post: $this->createPayload($cinemaId),
                    cookies: ['cinema_session' => $admin['secret']]
                ),
                403,
                'invalid_csrf',
            ],
        ];

        foreach ($cases as $name => [$request, $status, $error]) {
            $response = $this->dispatch($request);
            $this->assertSame($status, $response->getStatus(), $name);
            $this->assertSame(['ok' => false, 'error' => $error], $this->jsonBody($response), $name);
        }
        $this->assertSame($before, $this->businessRows(), 'Request bị chặn không được ghi phòng/ghế.');
    }

    public function testAdminCreatesRoomWithExactSeatGridInOneTransaction(): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $code = 'P-' . strtoupper(bin2hex(random_bytes(3)));
        $before = $this->dbNow();

        $response = $this->dispatch($this->post(self::PATH, $this->createPayload($cinemaId, [
            'code' => $code,
            'name' => 'Phòng <b>IMAX</b> & "VIP"',
            'row_count' => '3',
            'col_count' => '4',
        ]), $auth));

        $this->assertSame(201, $response->getStatus(), $response->getBody());
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'outcome', 'room_id', 'seat_count', 'updated_at'], array_keys($payload));
        $this->assertSame([true, 'created', 12], [$payload['ok'], $payload['outcome'], $payload['seat_count']]);
        $roomId = $payload['room_id'];
        $this->assertContains($roomId, $this->ids['rooms']);

        $room = $this->roomRow($roomId);
        $this->assertSame(
            [(string) $cinemaId, $code, 'Phòng <b>IMAX</b> & "VIP"', '3', '4', '1', '1'],
            array_map('strval', [$room['cinema_id'], $room['code'], $room['name'], $room['row_count'],
                $room['col_count'], $room['layout_version'], $room['is_active']])
        );
        $this->assertSame($room['created_at'], $room['updated_at']);
        $this->assertGreaterThanOrEqual($this->at($before), $room['updated_at'], 'Mốc thời gian lấy từ DB.');
        $this->assertSame($this->apiToken($room['updated_at']), $payload['updated_at']);

        $seats = $this->seatRows($roomId);
        $this->assertCount(12, $seats);
        $expected = [];
        foreach (['A', 'B', 'C'] as $r => $label) {
            for ($c = 1; $c <= 4; $c++) {
                $expected[] = [$label . $c, $label, $r + 1, $c, $this->standardSeatTypeId(), 1];
            }
        }
        $actual = array_map(static fn (array $s): array => [
            $s['code'], $s['row_label'], (int) $s['row_index'], (int) $s['col_index'], (int) $s['seat_type_id'], (int) $s['is_active'],
        ], $seats);
        $this->assertSame($expected, $actual);
        foreach ($seats as $seat) {
            $this->assertNotNull($seat['created_at']);
            $this->assertNotNull($seat['updated_at']);
        }
    }

    public function testMaximumGridIs26RowsBy30Columns(): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->createPayload($cinemaId, [
            'row_count' => '26',
            'col_count' => '30',
        ]), $auth));

        $this->assertSame(201, $response->getStatus(), $response->getBody());
        $payload = $this->jsonBody($response);
        $this->assertSame(780, $payload['seat_count']);
        $seats = $this->seatRows($payload['room_id']);
        $this->assertCount(780, $seats);
        $this->assertSame(['A1', 'Z30'], [$seats[0]['code'], $seats[779]['code']]);
        $this->assertSame(780, count(array_unique(array_column($seats, 'code'))));
    }

    #[DataProvider('invalidFieldProvider')]
    public function testBusinessValidationReturns422WithField(string $field, string $value): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->createPayload($cinemaId, [$field => $value]), $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_room', 'field' => $field]);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{string,string}> */
    public static function invalidFieldProvider(): array
    {
        return [
            'rows zero' => ['row_count', '0'],
            'rows 27' => ['row_count', '27'],
            'rows leading zero' => ['row_count', '05'],
            'rows letters' => ['row_count', 'a'],
            'rows empty' => ['row_count', ''],
            'rows decimal' => ['row_count', '2.0'],
            'cols zero' => ['col_count', '0'],
            'cols 31' => ['col_count', '31'],
            'cols 100' => ['col_count', '100'],
            'cols negative' => ['col_count', '-1'],
            'code empty' => ['code', ''],
            'code leading space' => ['code', ' R1'],
            'code inner space' => ['code', 'R 1'],
            'code unicode' => ['code', 'phòng1'],
            'code starts with dash' => ['code', '-R1'],
            'code 33 chars' => ['code', str_repeat('R', 33)],
            'name empty' => ['name', ''],
            'name blank' => ['name', '   '],
            'name control char' => ['name', "Phòng\x01"],
            'name 101 chars' => ['name', str_repeat('ả', 101)],
            'name invalid utf8' => ['name', "\xC3\x28"],
            'cinema letters' => ['cinema_id', 'x'],
            'cinema zero' => ['cinema_id', '0'],
            'cinema overflow' => ['cinema_id', '99999999999999999999'],
        ];
    }

    public function testBoundaryLengthsAreAccepted(): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->createPayload($cinemaId, [
            'code' => 'a' . str_repeat('_', 30) . 'Z',
            'name' => str_repeat('ả', 100),
            'row_count' => '1',
            'col_count' => '1',
        ]), $auth));

        $this->assertSame(201, $response->getStatus(), $response->getBody());
        $this->assertCount(1, $this->seatRows($this->jsonBody($response)['room_id']));
    }

    public function testMissingOrInactiveCinemaIs422(): void
    {
        $inactive = $this->insertCinema(false);
        $auth = $this->authenticatedFixture('admin');
        $missing = (int) $this->authPdo()->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM cinemas')->fetchColumn();
        $before = $this->businessRows();

        foreach (['inactive' => $inactive, 'missing' => $missing] as $name => $cinemaId) {
            $response = $this->dispatch($this->post(self::PATH, $this->createPayload($cinemaId), $auth));
            $this->assertSame(422, $response->getStatus(), $name);
            $this->assertSame(['ok' => false, 'error' => 'invalid_room', 'field' => 'cinema_id'], $this->jsonBody($response), $name);
        }
        $this->assertSame($before, $this->businessRows());
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('malformedProvider')]
    public function testMalformedRequestReturns400(array $payload): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $body = $this->createPayload($cinemaId);
        foreach ($payload as $key => $value) {
            if ($value === null) {
                unset($body[$key]);
            } else {
                $body[$key] = $value;
            }
        }

        $response = $this->dispatch($this->post(self::PATH, $body, $auth));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function malformedProvider(): array
    {
        return [
            'missing code' => [['code' => null]],
            'missing rows' => [['row_count' => null]],
            'missing cinema' => [['cinema_id' => null]],
            'array name' => [['name' => ['x']]],
            'array cols' => [['col_count' => ['3']]],
            'layout_version' => [['layout_version' => '2']],
            'is_active' => [['is_active' => '0']],
            'seat_type_id' => [['seat_type_id' => '2']],
            'seats' => [['seats' => 'A1']],
            'room_id' => [['room_id' => '1']],
            'expected_updated_at' => [['expected_updated_at' => '']],
            'id' => [['id' => '1']],
        ];
    }

    public function testDuplicateCodeInSameCinemaIs409ButOtherCinemaIsAllowed(): void
    {
        $cinemaId = $this->insertCinema();
        $otherCinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $code = 'DUP-' . strtoupper(bin2hex(random_bytes(3)));
        $existingId = $this->insertRoomRow($cinemaId, ['code' => $code]);
        $existing = $this->roomRow($existingId);
        $before = $this->businessRows();

        // UQ thật (collation không phân biệt hoa thường): khác hoa/thường vẫn trùng.
        foreach ([$code, strtolower($code)] as $candidate) {
            $response = $this->dispatch($this->post(self::PATH, $this->createPayload($cinemaId, ['code' => $candidate]), $auth));
            $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'room_code_conflict']);
        }
        $this->assertSame($before, $this->businessRows(), 'Trùng mã ⇒ rollback, không phòng/ghế mới.');
        $this->assertSame($existing, $this->roomRow($existingId));

        $response = $this->dispatch($this->post(self::PATH, $this->createPayload($otherCinemaId, ['code' => $code]), $auth));
        $this->assertSame(201, $response->getStatus(), $response->getBody());
    }

    public function testSeatGenerationFailureRollsBackRoomInsert(): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $double = new AdminRoomSeatInsertFailingPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->createPayload($cinemaId), $auth),
            new Database(null, $double)
        ));

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $double->roomInserts, 'Phòng đã được INSERT trong transaction trước khi sinh ghế lỗi.');
        $this->assertSame(1, $double->seatInserts);
        $this->assertSame(1, $double->rollbacks, 'Service phải rollback.');
        $this->assertStringNotContainsString(AdminRoomSeatInsertFailingPdo::MESSAGE_MARKER, $response->getBody());
        $this->assertSame($before, $this->businessRows(), 'Rollback: không còn phòng hay ghế nào.');
    }

    public function testMissingStandardSeatTypeIs409WithoutWrites(): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $double = new AdminRoomNoSeatTypePdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->createPayload($cinemaId), $auth),
            new Database(null, $double)
        ));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'seat_type_unavailable']);
        $this->assertSame(1, $double->lookups);
        $this->assertSame($before, $this->businessRows());
    }

    public function testBeginFailureIsDefiniteRollbackNotUnknown(): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $double = new AdminRoomBeginFailingPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->createPayload($cinemaId), $auth),
            new Database(null, $double)
        ));

        $this->assertJsonResponse($response, 503, ['ok' => false, 'error' => 'service_unavailable']);
        $this->assertSame(1, $double->beginAttempts);
        $this->assertSame($before, $this->businessRows());
    }

    public function testCommitOutcomeUnknownReturns503WithCandidateIdWithoutRetrying(): void
    {
        $cinemaId = $this->insertCinema();
        $auth = $this->authenticatedFixture('admin');
        $ackLost = new AdminRoomCommitLosesAckPdo($this->databaseDsn());

        $response = $this->withCoordinatorLock(fn () => $this->dispatch(
            $this->post(self::PATH, $this->createPayload($cinemaId, ['row_count' => '2', 'col_count' => '2']), $auth),
            new Database(null, $ackLost)
        ));

        $this->assertSame(503, $response->getStatus());
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'error', 'room_id'], array_keys($payload));
        $this->assertSame('commit_outcome_unknown', $payload['error']);
        $this->assertContains($payload['room_id'], $this->ids['rooms'] ?? [], 'dispatch() đã track phòng theo room_id.');
        $this->assertSame(1, $ackLost->commitAttempts, 'Không retry commit.');
        $this->assertCount(4, $this->seatRows($payload['room_id']), 'Commit thật đã ghi phòng và đủ ghế.');
        $this->assertStringNotContainsString(AdminRoomCommitLosesAckPdo::MESSAGE_MARKER, $response->getBody());
    }
}

/** PDO verify thật; các double bên dưới chỉ chặn đúng một điểm. */
abstract class AdminRoomVerifyPdo extends PDO
{
    public function __construct(string $dsn)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
}

/** INSERT phòng chạy thật; INSERT ghế ném lỗi storage ⇒ service phải rollback cả phòng. */
final class AdminRoomSeatInsertFailingPdo extends AdminRoomVerifyPdo
{
    public const MESSAGE_MARKER = 'admin room simulated seat insert failure';

    public int $roomInserts = 0;
    public int $seatInserts = 0;
    public int $rollbacks = 0;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $normalized = strtolower(ltrim($query));
        if (str_starts_with($normalized, 'insert into `seats`')) {
            $this->seatInserts++;
            throw new PDOException(self::MESSAGE_MARKER);
        }
        if (str_starts_with($normalized, 'insert into `rooms`')) {
            $this->roomInserts++;
        }
        return parent::prepare($query, $options);
    }

    public function rollBack(): bool
    {
        $this->rollbacks++;
        return parent::rollBack();
    }
}

/** Tra loại ghế `standard` luôn không thấy (giả lập thiếu/inactive) mà không sửa DB. */
final class AdminRoomNoSeatTypePdo extends AdminRoomVerifyPdo
{
    public int $lookups = 0;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'from `seat_types` where `code` = ?')) {
            $this->lookups++;
            $query = str_replace('where `code` = ?', 'where 1 = 0 and `code` = ?', $query);
        }
        return parent::prepare($query, $options);
    }
}

/** beginTransaction() lỗi trước mọi DML: kết quả chắc chắn là chưa ghi. */
final class AdminRoomBeginFailingPdo extends AdminRoomVerifyPdo
{
    public int $beginAttempts = 0;

    public function beginTransaction(): bool
    {
        $this->beginAttempts++;
        throw new PDOException('admin room simulated begin failure');
    }
}

/** Commit thật rồi mô phỏng client mất ACK. */
final class AdminRoomCommitLosesAckPdo extends AdminRoomVerifyPdo
{
    public const MESSAGE_MARKER = 'admin room simulated lost commit acknowledgement';

    public int $commitAttempts = 0;

    public function commit(): bool
    {
        $this->commitAttempts++;
        parent::commit();
        throw new PDOException(self::MESSAGE_MARKER);
    }
}
