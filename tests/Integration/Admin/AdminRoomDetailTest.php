<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `GET /api/admin/rooms/detail?room_id=N` qua route thật trên DB verify. */
final class AdminRoomDetailTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/api/admin/rooms/detail';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminRoomDetailTest');
    }

    public function testGuestAndCustomerAreRejected(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema());
        $customer = $this->authenticatedFixture('customer');

        $query = ['room_id' => (string) $roomId];
        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, $query, null)), 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, $query, $customer)), 403, ['ok' => false, 'error' => 'forbidden']);
    }

    public function testReturnsExactFieldsWithCinemaAndSeatCounts(): void
    {
        $cinemaId = $this->insertCinema();
        $roomId = $this->insertRoomRow($cinemaId, ['name' => '"Phòng" <i>1</i>']);
        $this->insertSeatRow($roomId, 'A1', 1, 1);
        $this->insertSeatRow($roomId, 'A2', 1, 2);
        $this->insertSeatRow($roomId, 'B1', 2, 1, false);
        $auth = $this->authenticatedFixture('admin');
        $cinema = $this->authPdo()->query("SELECT code, name FROM cinemas WHERE id = {$cinemaId}")->fetch();

        $response = $this->dispatch($this->get(self::PATH, ['room_id' => (string) $roomId], $auth));

        $this->assertJsonResponse($response, 200, [
            'ok' => true,
            'room' => [
                'id' => $roomId,
                'cinema_id' => $cinemaId,
                'cinema_code' => $cinema['code'],
                'cinema_name' => $cinema['name'],
                'code' => $this->roomRow($roomId)['code'],
                'name' => '"Phòng" <i>1</i>',
                'row_count' => 2,
                'col_count' => 3,
                'layout_version' => 4,
                'is_active' => true,
                'seat_count' => 3,
                'active_seat_count' => 2,
                'created_at' => '2030-03-01T00:00:00.000001Z',
                'updated_at' => '2030-03-02T03:04:05.654321Z',
            ],
        ]);
    }

    public function testLegacyNullTimestampsAreNull(): void
    {
        $roomId = $this->insertRoomRow($this->insertCinema(), ['created_at' => null, 'updated_at' => null]);
        $auth = $this->authenticatedFixture('admin');

        $room = $this->jsonBody($this->dispatch($this->get(self::PATH, ['room_id' => (string) $roomId], $auth)))['room'];

        $this->assertSame([null, null], [$room['created_at'], $room['updated_at']]);
    }

    public function testUnknownRoomIs404(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $missing = (int) $this->authPdo()->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM rooms')->fetchColumn();

        $response = $this->dispatch($this->get(self::PATH, ['room_id' => (string) $missing], $auth));

        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'room_not_found']);
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('invalidIdProvider')]
    public function testInvalidIdIs400(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, $query, $auth)), 400, ['ok' => false, 'error' => 'invalid_request']);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function invalidIdProvider(): array
    {
        return [
            'missing' => [[]],
            'zero' => [['room_id' => '0']],
            'negative' => [['room_id' => '-1']],
            'leading zero' => [['room_id' => '07']],
            'letters' => [['room_id' => 'x']],
            'array' => [['room_id' => ['1']]],
            'overflow' => [['room_id' => '99999999999999999999']],
        ];
    }
}
