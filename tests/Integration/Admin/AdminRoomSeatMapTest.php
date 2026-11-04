<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `GET /api/admin/rooms/seats?room_id=N` (sơ đồ ghế, Task 5.3 batch 2) qua route thật trên DB verify. */
final class AdminRoomSeatMapTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/api/admin/rooms/seats';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminRoomSeatMapTest');
    }

    public function testGuestAndCustomerCannotReadSeatMap(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $this->insertSeatRow($roomId, 'A1', 1, 1);
        $customer = $this->authenticatedFixture('customer');
        $query = ['room_id' => (string) $roomId];

        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, $query, null)), 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, $query, $customer)), 403, ['ok' => false, 'error' => 'forbidden']);
    }

    public function testUnknownRoomIsNotFound(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $missing = (int) $this->authPdo()->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM rooms')->fetchColumn();

        $response = $this->dispatch($this->get(self::PATH, ['room_id' => (string) $missing], $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'room_not_found']);
    }

    public function testReturnsGridOrderedWithTypesAndInactiveSeats(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema(), ['name' => '"Phòng" <i>1</i>']);
        // Chèn lộn thứ tự để chứng minh API sắp theo hàng rồi cột, không theo id.
        $b1 = $this->insertSeatRow($roomId, 'B1', 2, 1);
        $a2 = $this->insertSeatRow($roomId, 'A2', 1, 2, true, $this->vipSeatTypeId());
        $a1 = $this->insertSeatRow($roomId, 'A1', 1, 1, false);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->get(self::PATH, ['room_id' => (string) $roomId], $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'room', 'seat_types', 'seats'], array_keys($payload));
        $this->assertTrue($payload['ok']);
        $this->assertSame([
            'id' => $roomId,
            'code' => $this->roomRow($roomId)['code'],
            'name' => '"Phòng" <i>1</i>',
            'row_count' => 2,
            'col_count' => 3,
            'layout_version' => 4,
            'updated_at' => '2030-03-02T03:04:05.654321Z',
        ], $payload['room']);
        $this->assertSame(['standard', 'vip'], array_column($payload['seat_types'], 'code'));
        foreach ($payload['seat_types'] as $type) {
            $this->assertSame(['code', 'name'], array_keys($type));
            $this->assertIsString($type['name']);
        }
        $this->assertSame([
            ['id' => $a1, 'code' => 'A1', 'row_label' => 'A', 'row_index' => 1, 'col_index' => 1,
                'seat_type_code' => 'standard', 'is_active' => false],
            ['id' => $a2, 'code' => 'A2', 'row_label' => 'A', 'row_index' => 1, 'col_index' => 2,
                'seat_type_code' => 'vip', 'is_active' => true],
            ['id' => $b1, 'code' => 'B1', 'row_label' => 'B', 'row_index' => 2, 'col_index' => 1,
                'seat_type_code' => 'standard', 'is_active' => true],
        ], $payload['seats']);
        $this->assertSame($before, $this->businessRows(), 'Đọc sơ đồ không ghi dữ liệu nghiệp vụ.');
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('malformedRoomIdProvider')]
    public function testRejectsMissingOrMalformedRoomId(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatch($this->get(self::PATH, $query, $auth));

        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'invalid_request']);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function malformedRoomIdProvider(): array
    {
        return [
            'missing' => [[]],
            'zero' => [['room_id' => '0']],
            'letters' => [['room_id' => 'abc']],
        ];
    }
}
