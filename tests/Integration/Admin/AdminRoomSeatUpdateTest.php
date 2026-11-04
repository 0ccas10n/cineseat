<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `POST /api/admin/rooms/seats/update` (đổi loại / khóa / mở ghế theo lô, Task 5.3 batch 2)
 * qua route thật trên DB verify.
 */
final class AdminRoomSeatUpdateTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/api/admin/rooms/seats/update';
    /** `updated_at` mặc định của `insertRoomRow()` ở dạng API. */
    private const TOKEN = '2030-03-02T03:04:05.654321Z';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminRoomSeatUpdateTest');
    }

    public function testGuestCustomerAndBadCsrfCannotUpdateSeats(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $body = $this->body($roomId, [$seats['A1']]);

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

    public function testSetsVipOnSelectedSeatsOnly(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $roomBefore = $this->roomRow($roomId);
        $seatsBefore = $this->seatRowsById($roomId);

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [$seats['A1'], $seats['B2']]), $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'outcome', 'room_id', 'changed_count', 'updated_at'], array_keys($payload));
        $this->assertSame([true, 'updated', $roomId, 2], [$payload['ok'], $payload['outcome'], $payload['room_id'], $payload['changed_count']]);
        $this->assertGreaterThan(self::TOKEN, $payload['updated_at']);

        $roomAfter = $this->roomRow($roomId);
        $this->assertSame($this->apiToken($roomAfter['updated_at']), $payload['updated_at']);
        unset($roomBefore['updated_at'], $roomAfter['updated_at']);
        $this->assertSame($roomBefore, $roomAfter, 'Phòng chỉ đổi updated_at (layout_version giữ nguyên).');

        $seatsAfter = $this->seatRowsById($roomId);
        $vip = $this->vipSeatTypeId();
        foreach ($seatsBefore as $id => $before) {
            $after = $seatsAfter[$id];
            if (in_array($id, [$seats['A1'], $seats['B2']], true)) {
                $this->assertSame($vip, (int) $after['seat_type_id'], "Ghế {$before['code']} phải thành VIP.");
                unset($before['seat_type_id'], $before['updated_at'], $after['seat_type_id'], $after['updated_at']);
            }
            $this->assertSame($before, $after, "Ghế {$before['code']} chỉ đổi loại (nếu được chọn).");
        }
    }

    public function testStaleTokenRejectsWithoutChangingSeats(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [$seats['A1']], [
            'expected_updated_at' => '2030-03-02T03:04:05.654320Z',
        ]), $auth));

        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'stale_room']);
        $this->assertSame($before, $this->businessRows(), 'Stale ⇒ không ghế/phòng nào đổi.');
    }

    public function testSeatFromAnotherRoomRejectsWholeBatch(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        [, $otherSeats] = $this->roomWithGrid();
        $missing = (int) $this->authPdo()->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM seats')->fetchColumn();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        foreach ([
            'ghế phòng khác' => [$seats['A1'], $otherSeats['A2']],
            'id không tồn tại' => [$missing],
        ] as $case => $seatIds) {
            $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, $seatIds), $auth));

            $this->assertSame(422, $response->getStatus(), $case . ': ' . $response->getBody());
            $this->assertSame(['ok' => false, 'error' => 'invalid_room', 'field' => 'seat_ids'], $this->jsonBody($response), $case);
            $this->assertSame($before, $this->businessRows(), "{$case}: cả hai phòng không đổi.");
        }
    }

    public function testRejectsDuplicateSeatIds(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [$seats['A1'], $seats['A1']]), $auth));

        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'invalid_room', 'field' => 'seat_ids']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testRejectsUnknownOrMissingSeatTypeCode(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();
        $missingCode = $this->body($roomId, [$seats['A1']]);
        unset($missingCode['seat_type_code']);

        foreach ([
            'mã lạ' => $this->body($roomId, [$seats['A1']], ['seat_type_code' => 'premium']),
            'thiếu mã với set_type' => $missingCode,
        ] as $case => $body) {
            $response = $this->dispatch($this->post(self::PATH, $body, $auth));

            $this->assertSame(422, $response->getStatus(), $case . ': ' . $response->getBody());
            $this->assertSame(['ok' => false, 'error' => 'invalid_room', 'field' => 'seat_type_code'], $this->jsonBody($response), $case);
            $this->assertSame($before, $this->businessRows(), $case);
        }
    }

    /**
     * @param array<string,mixed> $overrides
     * @param list<string> $remove
     */
    #[DataProvider('malformedRequestProvider')]
    public function testRejectsMalformedRequest(array $overrides, array $remove): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $body = $this->body($roomId, [$seats['A1']], $overrides);
        foreach ($remove as $field) {
            unset($body[$field]);
        }
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $body, $auth));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->businessRows());
    }

    /** @return array<string,array{array<string,mixed>,list<string>}> */
    public static function malformedRequestProvider(): array
    {
        return [
            'thiếu seat_ids' => [[], ['seat_ids']],
            'seat_ids là chuỗi' => [['seat_ids' => '1'], []],
            'seat_ids rỗng' => [['seat_ids' => []], []],
            'seat_ids có 0' => [['seat_ids' => ['0']], []],
            'seat_ids có chữ' => [['seat_ids' => ['x']], []],
            'action lạ' => [['action' => 'delete'], []],
            'deactivate kèm seat_type_code' => [['action' => 'deactivate'], []],
            'gửi kèm row_count' => [['row_count' => '9'], []],
            'gửi kèm is_active' => [['is_active' => '0'], []],
            'gửi kèm layout_version' => [['layout_version' => '9'], []],
            'gửi kèm code' => [['code' => 'X'], []],
            'token sai dạng' => [['expected_updated_at' => '2030-03-02 03:04:05'], []],
        ];
    }

    public function testRejectsMoreThanMaxSeatIds(): void
    {
        [$roomId] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        // 26 × 30 = 780 là trần một phòng; 781 id bị chặn ở hình dạng request.
        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, range(1, 781)), $auth));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testUnknownRoomIsNotFound(): void
    {
        [, $seats] = $this->roomWithGrid();
        $missing = (int) $this->authPdo()->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM rooms')->fetchColumn();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->body($missing, [$seats['A1']]), $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'room_not_found']);
        $this->assertSame($before, $this->businessRows());
    }

    public function testSetTypeDoesNotRequirePriceRule(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $cinemaId = (int) $this->roomRow($roomId)['cinema_id'];
        $statement = $this->authPdo()->prepare('SELECT COUNT(*) FROM price_rules WHERE cinema_id = ?');
        $statement->execute([$cinemaId]);
        $this->assertSame(0, (int) $statement->fetchColumn(), 'Tiền đề: rạp fixture không có quy tắc giá nào.');
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [$seats['A1']]), $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame(['updated', 1], [$this->jsonBody($response)['outcome'], $this->jsonBody($response)['changed_count']]);
        $this->assertSame($this->vipSeatTypeId(), (int) $this->seatRowsById($roomId)[$seats['A1']]['seat_type_id']);
    }

    public function testDeactivatesAndReactivatesSeats(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $deactivate = $this->body($roomId, [$seats['A1'], $seats['A2']], ['action' => 'deactivate']);
        unset($deactivate['seat_type_code']);

        $first = $this->dispatch($this->post(self::PATH, $deactivate, $auth));

        $this->assertSame(200, $first->getStatus(), $first->getBody());
        $firstPayload = $this->jsonBody($first);
        $this->assertSame(['updated', 2], [$firstPayload['outcome'], $firstPayload['changed_count']]);
        $rows = $this->seatRowsById($roomId);
        $this->assertSame([0, 0, 1], [(int) $rows[$seats['A1']]['is_active'], (int) $rows[$seats['A2']]['is_active'], (int) $rows[$seats['A3']]['is_active']]);

        $activate = $this->body($roomId, [$seats['A1']], ['action' => 'activate', 'expected_updated_at' => $firstPayload['updated_at']]);
        unset($activate['seat_type_code']);
        $second = $this->dispatch($this->post(self::PATH, $activate, $auth));

        $this->assertSame(200, $second->getStatus(), $second->getBody());
        $secondPayload = $this->jsonBody($second);
        $this->assertSame(['updated', 1], [$secondPayload['outcome'], $secondPayload['changed_count']]);
        $this->assertGreaterThan($firstPayload['updated_at'], $secondPayload['updated_at']);

        $map = $this->jsonBody($this->dispatch($this->get('/api/admin/rooms/seats', ['room_id' => (string) $roomId], $auth)));
        $active = array_column($map['seats'], 'is_active', 'code');
        $this->assertSame(['A1' => true, 'A2' => false, 'A3' => true, 'B1' => true, 'B2' => true, 'B3' => true], $active);
        $this->assertSame(array_fill(0, 6, 'standard'), array_column($map['seats'], 'seat_type_code'), 'Khóa/mở không đổi loại ghế.');
        $this->assertSame($secondPayload['updated_at'], $map['room']['updated_at']);
    }

    public function testMixedBatchCountsOnlyChangedSeats(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $a1 = $this->insertSeatRow($roomId, 'A1', 1, 1, false);
        $b1 = $this->insertSeatRow($roomId, 'B1', 2, 1);
        $auth = $this->authenticatedFixture('admin');
        $a1Before = $this->seatRowsById($roomId)[$a1];
        $body = $this->body($roomId, [$a1, $b1], ['action' => 'deactivate']);
        unset($body['seat_type_code']);

        $response = $this->dispatch($this->post(self::PATH, $body, $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame(['updated', 1], [$this->jsonBody($response)['outcome'], $this->jsonBody($response)['changed_count']]);
        $rows = $this->seatRowsById($roomId);
        $this->assertSame($a1Before, $rows[$a1], 'A1 đã inactive: không bị ghi lại (updated_at giữ giá trị fixture).');
        $this->assertSame(0, (int) $rows[$b1]['is_active']);
    }

    public function testAllSeatsAlreadyInTargetIsUnchanged(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->post(self::PATH, $this->body($roomId, [$seats['A1'], $seats['B3']], [
            'seat_type_code' => 'standard',
        ]), $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'outcome' => 'unchanged',
            'room_id' => $roomId,
            'changed_count' => 0,
            'updated_at' => self::TOKEN,
        ]);
        $this->assertSame($before, $this->businessRows(), 'unchanged ⇒ không DML, rooms.updated_at giữ nguyên.');
    }

    public function testPublishedInventoryIsNotTouched(): void
    {
        [$roomId, $seats] = $this->roomWithGrid();
        $showtimeId = $this->insertShowtime($roomId, $this->insertMovie(), 'open');
        $this->insertSnapshotRow($showtimeId, $seats['A1'], $roomId);
        $this->insertSnapshotRow($showtimeId, $seats['B1'], $roomId);
        $auth = $this->authenticatedFixture('admin');
        $snapshotBefore = $this->snapshotRows($showtimeId);
        $this->assertCount(2, $snapshotBefore);
        $showtimesBefore = $this->roomShowtimeRows($roomId);

        $deactivate = $this->body($roomId, [$seats['A1']], ['action' => 'deactivate']);
        unset($deactivate['seat_type_code']);
        $first = $this->dispatch($this->post(self::PATH, $deactivate, $auth));
        $this->assertSame(200, $first->getStatus(), $first->getBody());

        $second = $this->dispatch($this->post(self::PATH, $this->body($roomId, [$seats['B1']], [
            'expected_updated_at' => $this->jsonBody($first)['updated_at'],
        ]), $auth));
        $this->assertSame(200, $second->getStatus(), $second->getBody());

        $this->assertSame(0, (int) $this->seatRowsById($roomId)[$seats['A1']]['is_active'], 'Ghế vật lý đã khóa.');
        $this->assertSame($snapshotBefore, $this->snapshotRows($showtimeId), 'Inventory suất đã publish giữ nguyên.');
        $this->assertSame($showtimesBefore, $this->roomShowtimeRows($roomId), 'Suất chiếu của phòng không đổi.');
    }

    public function testDeactivatesWholeMaxRoomInOneRequest(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $created = $this->dispatch($this->post('/api/admin/rooms', $this->createPayload($this->insertCinema(), [
            'row_count' => '26',
            'col_count' => '30',
        ]), $auth));
        $this->assertSame(201, $created->getStatus(), $created->getBody());
        $createdPayload = $this->jsonBody($created);
        $roomId = $createdPayload['room_id'];
        $seatIds = array_map(static fn(array $row): int => (int) $row['id'], $this->seatRows($roomId));
        $this->assertCount(780, $seatIds);

        $body = $this->body($roomId, $seatIds, [
            'action' => 'deactivate',
            'expected_updated_at' => $createdPayload['updated_at'],
        ]);
        unset($body['seat_type_code']);
        $response = $this->dispatch($this->post(self::PATH, $body, $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame(['updated', 780], [$this->jsonBody($response)['outcome'], $this->jsonBody($response)['changed_count']]);
        $statement = $this->authPdo()->prepare('SELECT COUNT(*) FROM seats WHERE room_id = ? AND is_active = 1');
        $statement->execute([$roomId]);
        $this->assertSame(0, (int) $statement->fetchColumn());
    }

    // ==============================================================
    // Helper
    // ==============================================================

    /**
     * Phòng 2×3 (fixture) đủ 6 ghế standard A1..B3.
     *
     * @return array{int, array<string,int>}
     */
    private function roomWithGrid(): array
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $seats = [];
        foreach (['A' => 1, 'B' => 2] as $label => $row) {
            for ($col = 1; $col <= 3; $col++) {
                $seats[$label . $col] = $this->insertSeatRow($roomId, $label . $col, $row, $col);
            }
        }
        return [$roomId, $seats];
    }

    /**
     * @param list<int> $seatIds
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function body(int $roomId, array $seatIds, array $overrides = []): array
    {
        return array_merge([
            'room_id' => (string) $roomId,
            'expected_updated_at' => self::TOKEN,
            'action' => 'set_type',
            'seat_type_code' => 'vip',
            'seat_ids' => array_map('strval', $seatIds),
        ], $overrides);
    }

    /** @return list<array<string,mixed>> */
    private function roomShowtimeRows(int $roomId): array
    {
        $statement = $this->authPdo()->prepare('SELECT * FROM showtimes WHERE room_id = ? ORDER BY id');
        $statement->execute([$roomId]);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<int,array<string,mixed>> Toàn row ghế của phòng, khóa theo id. */
    private function seatRowsById(int $roomId): array
    {
        $rows = [];
        foreach ($this->seatRows($roomId) as $row) {
            $rows[(int) $row['id']] = $row;
        }
        return $rows;
    }
}
