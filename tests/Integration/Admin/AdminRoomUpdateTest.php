<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `POST /api/admin/rooms/update` (chỉ mã + tên, stale token) qua route thật trên DB verify. */
final class AdminRoomUpdateTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/api/admin/rooms/update';
    private const TOKEN = '2030-03-02T03:04:05.654321Z';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminRoomUpdateTest');
    }

    public function testGuestCustomerAndBadCsrfCannotUpdate(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $body = $this->body($roomId, ['name' => 'Bị chặn']);

        $cases = [
            'guest' => [$this->post(self::PATH, $body, null), 401, 'unauthenticated'],
            'customer' => [$this->post(self::PATH, $body, $customer), 403, 'forbidden'],
            'missing csrf' => [$this->post(self::PATH, $body, $admin, ''), 403, 'invalid_csrf'],
            'wrong csrf' => [$this->post(self::PATH, $body, $admin, 'nope'), 403, 'invalid_csrf'],
        ];
        foreach ($cases as $name => [$request, $status, $error]) {
            $response = $this->dispatch($request);
            $this->assertSame($status, $response->getStatus(), $name);
            $this->assertSame(['ok' => false, 'error' => $error], $this->jsonBody($response), $name);
        }
        $this->assertSame($before, $this->businessRows());
    }

    public function testUpdatesCodeAndNameKeepingSeatsLayoutAndShowtimes(): void
    {
        $cinemaId = $this->insertCinema();
        $roomId = $this->insertRoomRow($cinemaId);
        $this->insertSeatRow($roomId, 'A1', 1, 1);
        $this->insertSeatRow($roomId, 'A2', 1, 2, false);
        $showtimeId = $this->insertShowtime($roomId, $this->insertMovie(), 'draft');
        $auth = $this->authenticatedFixture('admin');
        $roomBefore = $this->roomRow($roomId);
        $seatsBefore = $this->seatRows($roomId);
        $showtimesBefore = $this->showtimeRows($roomId);
        $newCode = 'RN-' . strtoupper(bin2hex(random_bytes(3)));

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [
            'code' => $newCode,
            'name' => 'Tên mới <script>x</script>',
        ]), $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'outcome', 'room_id', 'updated_at'], array_keys($payload));
        $this->assertSame([true, 'updated', $roomId], [$payload['ok'], $payload['outcome'], $payload['room_id']]);
        $this->assertGreaterThan(self::TOKEN, $payload['updated_at']);

        $roomAfter = $this->roomRow($roomId);
        $this->assertSame($newCode, $roomAfter['code']);
        $this->assertSame('Tên mới <script>x</script>', $roomAfter['name']);
        $this->assertSame($this->apiToken($roomAfter['updated_at']), $payload['updated_at']);
        unset($roomBefore['code'], $roomBefore['name'], $roomBefore['updated_at'],
            $roomAfter['code'], $roomAfter['name'], $roomAfter['updated_at']);
        $this->assertSame($roomBefore, $roomAfter, 'cinema_id, kích thước, layout_version, is_active, created_at giữ nguyên.');
        $this->assertSame($seatsBefore, $this->seatRows($roomId), 'Ghế giữ nguyên toàn row.');
        $this->assertSame($showtimesBefore, $this->showtimeRows($roomId), 'Suất chiếu giữ nguyên toàn row.');
        $this->assertNotEmpty($showtimesBefore);
        $this->assertSame($showtimeId, (int) $showtimesBefore[0]['id']);
    }

    public function testNoOpReturnsUnchangedWithoutWrite(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $auth = $this->authenticatedFixture('admin');
        $room = $this->roomRow($roomId);
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [
            'code' => $room['code'],
            'name' => $room['name'],
        ]), $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true, 'outcome' => 'unchanged', 'room_id' => $roomId, 'updated_at' => self::TOKEN,
        ]);
        $this->assertSame($before, $this->businessRows(), 'No-op không DML, updated_at giữ nguyên.');
    }

    public function testStaleTokenIs409EvenForNoOpAndDoesNotWrite(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $auth = $this->authenticatedFixture('admin');
        $room = $this->roomRow($roomId);
        $before = $this->businessRows();

        foreach (['changed' => ['name' => 'Ghi đè'], 'no-op' => ['code' => $room['code'], 'name' => $room['name']]] as $name => $fields) {
            $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, $fields + [
                'expected_updated_at' => '2030-03-02T03:04:05.654320Z',
            ]), $auth));
            $this->assertSame(409, $response->getStatus(), $name);
            $this->assertSame(['ok' => false, 'error' => 'stale_room'], $this->jsonBody($response), $name);
        }
        $this->assertSame($before, $this->businessRows());
    }

    public function testSecondWriterWithOldTokenIsStaleAfterFirstUpdate(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $auth = $this->authenticatedFixture('admin');

        $first = $this->dispatch($this->post(self::PATH, $this->body($roomId, ['name' => 'Lần 1']), $auth));
        $this->assertSame(200, $first->getStatus(), $first->getBody());
        $afterFirst = $this->roomRow($roomId);

        $second = $this->dispatch($this->post(self::PATH, $this->body($roomId, ['name' => 'Lần 2']), $auth));
        $this->assertJsonResponse($second, 409, ['ok' => false, 'error' => 'stale_room']);
        $this->assertSame($afterFirst, $this->roomRow($roomId));

        $third = $this->dispatch($this->post(self::PATH, $this->body($roomId, [
            'name' => 'Lần 3',
            'expected_updated_at' => $this->jsonBody($first)['updated_at'],
        ]), $auth));
        $this->assertSame(200, $third->getStatus(), $third->getBody());
        $this->assertSame('Lần 3', $this->roomRow($roomId)['name']);
    }

    public function testDuplicateCodeInSameCinemaIs409(): void
    {
        $cinemaId = $this->insertCinema();
        $taken = 'TK-' . strtoupper(bin2hex(random_bytes(3)));
        $this->insertRoomRow($cinemaId, ['code' => $taken]);
        $roomId = $this->insertRoomRow($cinemaId);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        foreach ([$taken, strtolower($taken)] as $code) {
            $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, ['code' => $code]), $auth));
            $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'room_code_conflict']);
        }
        $this->assertSame($before, $this->businessRows());
    }

    public function testChangingOnlyCaseOfOwnCodeIsAllowed(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema(), ['code' => 'case-' . bin2hex(random_bytes(3))]);
        $auth = $this->authenticatedFixture('admin');
        $upper = strtoupper((string) $this->roomRow($roomId)['code']);

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, ['code' => $upper]), $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame($upper, $this->roomRow($roomId)['code']);
    }

    public function testLegacyCodeOutsidePatternIsKeptWhenOnlyNameChanges(): void
    {
        $legacy = 'Phòng 1 ' . bin2hex(random_bytes(3));
        $roomId = $this->insertRoomRow($this->insertCinema(), ['code' => $legacy]);
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, ['code' => $legacy, 'name' => 'Tên mới']), $auth));
        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame([$legacy, 'Tên mới'], [$this->roomRow($roomId)['code'], $this->roomRow($roomId)['name']]);

        $token = $this->apiToken($this->roomRow($roomId)['updated_at']);
        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [
            'code' => $legacy . ' x',
            'expected_updated_at' => $token,
        ]), $auth));
        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_room', 'field' => 'code']);
    }

    public function testLegacyNullTokenUsesEmptyString(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema(), ['updated_at' => null]);
        $auth = $this->authenticatedFixture('admin');
        $room = $this->roomRow($roomId);

        $noOp = $this->dispatch($this->post(self::PATH, $this->body($roomId, [
            'code' => $room['code'], 'name' => $room['name'], 'expected_updated_at' => '',
        ]), $auth));
        $this->assertJsonResponse($noOp, 200, ['ok' => true, 'outcome' => 'unchanged', 'room_id' => $roomId, 'updated_at' => null]);

        $stale = $this->dispatch($this->post(self::PATH, $this->body($roomId, ['name' => 'X']), $auth));
        $this->assertJsonResponse($stale, 409, ['ok' => false, 'error' => 'stale_room']);

        $updated = $this->dispatch($this->post(self::PATH, $this->body($roomId, ['name' => 'X', 'expected_updated_at' => '']), $auth));
        $this->assertSame(200, $updated->getStatus(), $updated->getBody());
        $this->assertNotNull($this->roomRow($roomId)['updated_at']);
    }

    #[DataProvider('invalidFieldProvider')]
    public function testInvalidNewValuesAre422(string $field, string $value): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [$field => $value]), $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_room', 'field' => $field]);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{string,string}> */
    public static function invalidFieldProvider(): array
    {
        return [
            'code empty' => ['code', ''],
            'code space' => ['code', 'R 2'],
            'code 33' => ['code', str_repeat('x', 33)],
            'name blank' => ['name', '  '],
            'name control' => ['name', "A\x7F"],
            'name 101' => ['name', str_repeat('n', 101)],
        ];
    }

    public function testUnknownRoomIs404(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $missing = (int) $this->authPdo()->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM rooms')->fetchColumn();

        $response = $this->dispatch($this->post(self::PATH, $this->body($missing), $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'room_not_found']);
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('malformedProvider')]
    public function testMalformedRequestReturns400(array $overrides): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $body = $this->body($roomId);
        foreach ($overrides as $key => $value) {
            if ($value === null) {
                unset($body[$key]);
            } else {
                $body[$key] = is_string($value) ? str_replace('{room}', (string) $roomId, $value) : $value;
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
            'missing token' => [['expected_updated_at' => null]],
            'token without micros' => [['expected_updated_at' => '2030-03-02T03:04:05Z']],
            'token sql format' => [['expected_updated_at' => '2030-03-02 03:04:05.654321']],
            'token impossible date' => [['expected_updated_at' => '2030-02-30T03:04:05.654321Z']],
            'missing room id' => [['room_id' => null]],
            'room id zero' => [['room_id' => '0']],
            'room id padded' => [['room_id' => '0{room}']],
            'missing name' => [['name' => null]],
            'array code' => [['code' => ['x']]],
            'row_count' => [['row_count' => '3']],
            'col_count' => [['col_count' => '3']],
            'cinema_id' => [['cinema_id' => '1']],
            'layout_version' => [['layout_version' => '9']],
            'is_active' => [['is_active' => '0']],
            'updated_at' => [['updated_at' => '']],
        ];
    }

    // ==============================================================

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function body(int $roomId, array $overrides = []): array
    {
        $room = $this->roomExists($roomId) ? $this->roomRow($roomId) : ['code' => 'X1', 'name' => 'X'];
        return array_merge([
            'room_id' => (string) $roomId,
            'expected_updated_at' => self::TOKEN,
            'code' => (string) $room['code'],
            'name' => (string) $room['name'],
        ], $overrides);
    }

    private function roomExists(int $roomId): bool
    {
        $statement = $this->authPdo()->prepare('SELECT COUNT(*) FROM rooms WHERE id = ?');
        $statement->execute([$roomId]);
        return (int) $statement->fetchColumn() === 1;
    }

    /** @return list<array<string,mixed>> */
    private function showtimeRows(int $roomId): array
    {
        $statement = $this->authPdo()->prepare('SELECT * FROM showtimes WHERE room_id = ? ORDER BY id');
        $statement->execute([$roomId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
