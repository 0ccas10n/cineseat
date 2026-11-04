<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `GET /api/admin/rooms` qua route thật trên DB verify. */
final class AdminRoomListTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/api/admin/rooms';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminRoomListTest');
    }

    public function testGuestAndCustomerAreRejected(): void
    {
        $customer = $this->authenticatedFixture('customer');

        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, [], null)), 401, ['ok' => false, 'error' => 'unauthenticated']);
        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, [], $customer)), 403, ['ok' => false, 'error' => 'forbidden']);
    }

    public function testListsNewestFirstWithSeatCountsAndInactiveRooms(): void
    {
        $cinemaId = $this->insertCinema();
        $older = $this->insertRoomRow($cinemaId, ['name' => '<b>Cũ</b>', 'row_count' => 1, 'col_count' => 2]);
        $this->insertSeatRow($older, 'A1', 1, 1);
        $this->insertSeatRow($older, 'A2', 1, 2, false);
        $newer = $this->insertRoomRow($cinemaId, ['is_active' => 0, 'updated_at' => null]);
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->get(self::PATH, ['per_page' => '2'], $auth));

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame($before, $this->businessRows(), 'GET không ghi.');
        $payload = $this->jsonBody($response);
        $this->assertSame(['ok', 'items', 'pagination'], array_keys($payload));
        $this->assertSame(['page' => 1, 'per_page' => 2, 'has_more' => true], $payload['pagination']);
        $cinemaName = (string) $this->authPdo()->query("SELECT name FROM cinemas WHERE id = {$cinemaId}")->fetchColumn();
        $newerRow = $this->roomRow($newer);
        $olderRow = $this->roomRow($older);
        $this->assertSame([
            [
                'id' => $newer, 'cinema_name' => $cinemaName, 'code' => $newerRow['code'], 'name' => 'Phòng fixture',
                'row_count' => 2, 'col_count' => 3, 'seat_count' => 0, 'is_active' => false, 'updated_at' => null,
            ],
            [
                'id' => $older, 'cinema_name' => $cinemaName, 'code' => $olderRow['code'], 'name' => '<b>Cũ</b>',
                'row_count' => 1, 'col_count' => 2, 'seat_count' => 2, 'is_active' => true,
                'updated_at' => '2030-03-02T03:04:05.654321Z',
            ],
        ], $payload['items']);
    }

    public function testPaginationPastEndIsEmpty(): void
    {
        $this->insertRoomRow($this->insertCinema());
        $auth = $this->authenticatedFixture('admin');
        $total = (int) $this->authPdo()->query('SELECT COUNT(*) FROM rooms')->fetchColumn();

        $response = $this->dispatch($this->get(self::PATH, ['page' => (string) ($total + 1), 'per_page' => '1'], $auth));

        $payload = $this->jsonBody($response);
        $this->assertSame([], $payload['items']);
        $this->assertFalse($payload['pagination']['has_more']);
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('invalidQueryProvider')]
    public function testInvalidPaginationIs400(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $this->assertJsonResponse($this->dispatch($this->get(self::PATH, $query, $auth)), 400, ['ok' => false, 'error' => 'invalid_request']);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function invalidQueryProvider(): array
    {
        return [
            'page zero' => [['page' => '0']],
            'page leading zero' => [['page' => '01']],
            'page array' => [['page' => ['1']]],
            'per_page 101' => [['per_page' => '101']],
            'per_page letters' => [['per_page' => 'x']],
            'page overflow' => [['page' => '99999999999999999999']],
        ];
    }
}
