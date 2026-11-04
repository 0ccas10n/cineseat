<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

/**
 * Fixture cho test API/trang quản trị phòng (Task 5.3), dựng trên AdminMovieFixtureTrait: cùng guard
 * env + UUID, advisory lock `fixture-dml`, baseline toàn row và xoá theo đúng ID đã track.
 *
 * Mọi request `POST /api/admin/rooms` đi qua `dispatch()` ở đây: phản hồi 201 (hoặc
 * `commit_outcome_unknown` có `room_id`) được track NGAY theo `room_id` cùng toàn bộ ghế của
 * đúng phòng đó, trước mọi assertion — nên ca negative bị tạo nhầm vẫn đỏ nhưng teardown biết
 * exact id để dọn. 201 không đọc được ownership ⇒ fail-closed, không đoán id.
 */
trait AdminRoomFixtureTrait
{
    use AdminMovieFixtureTrait {
        dispatch as dispatchRoute;
    }

    private function roomFixtureSetUp(): void
    {
        $this->movieFixtureSetUp();
    }

    private function roomFixtureTearDown(string $label): void
    {
        $this->movieFixtureTearDown($label);
    }

    private function dispatch(Request $request, ?Database $database = null): Response
    {
        $response = $this->dispatchRoute($request, $database);
        if ($request->getMethod() !== 'POST' || $request->getPath() !== '/api/admin/rooms') {
            return $response;
        }

        $payload = json_decode($response->getBody(), true);
        $roomId = is_array($payload) ? ($payload['room_id'] ?? null) : null;
        if ($response->getStatus() === 201) {
            if (!is_array($payload) || ($payload['outcome'] ?? null) !== 'created' || !is_int($roomId) || $roomId <= 0) {
                $this->fail('201 nhưng phản hồi không cho biết ownership; không track, cần kiểm tay: ' . $response->getBody());
            }
            $this->trackCreatedRoom($roomId);
        } elseif (is_array($payload) && ($payload['error'] ?? null) === 'commit_outcome_unknown' && is_int($roomId) && $roomId > 0) {
            $this->trackCreatedRoom($roomId);
        }
        return $response;
    }

    /** Track phòng vừa tạo qua API và mọi ghế thuộc đúng phòng đó (nếu commit đã ghi). */
    private function trackCreatedRoom(int $roomId): void
    {
        $statement = $this->authPdo()->prepare('SELECT COUNT(*) FROM rooms WHERE id = ?');
        $statement->execute([$roomId]);
        if ((int) $statement->fetchColumn() === 0) {
            return;
        }
        $this->trackId('rooms', $roomId);
        foreach ($this->seatRows($roomId) as $seat) {
            $this->trackId('seats', (int) $seat['id']);
        }
    }

    private function insertCinema(bool $active = true): int
    {
        $tag = bin2hex(random_bytes(6));
        $this->authPdo()->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, ?)'
        )->execute(['adm-rm-c-' . $tag, 'Rạp test ' . $tag, 'addr', 'Asia/Ho_Chi_Minh', $active ? 1 : 0]);

        return $this->trackId('cinemas');
    }

    /** @param array<string,mixed> $overrides */
    private function insertRoomRow(int $cinemaId, array $overrides = []): int
    {
        $row = array_merge([
            'cinema_id' => $cinemaId,
            'code' => 'RM-' . strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Phòng fixture',
            'row_count' => 2,
            'col_count' => 3,
            'layout_version' => 4,
            'is_active' => 1,
            'created_at' => '2030-03-01 00:00:00.000001',
            'updated_at' => '2030-03-02 03:04:05.654321',
        ], $overrides);

        $columns = array_keys($row);
        $this->authPdo()->prepare(
            'INSERT INTO rooms (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        )->execute(array_values($row));

        return $this->trackId('rooms');
    }

    private function insertSeatRow(int $roomId, string $code, int $rowIndex, int $colIndex, bool $active = true): int
    {
        $this->authPdo()->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $roomId, $this->standardSeatTypeId(), $code, $code[0], $rowIndex, $colIndex, $active ? 1 : 0,
            '2030-03-01 00:00:00.000001', '2030-03-01 00:00:00.000002',
        ]);

        return $this->trackId('seats');
    }

    /** Loại ghế thường có sẵn trên DB verify (seed `standard`); không tạo/sửa ở test. */
    private function standardSeatTypeId(): int
    {
        $id = $this->authPdo()->query("SELECT id FROM seat_types WHERE code = 'standard' AND is_active = 1")->fetchColumn();
        if ($id === false) {
            $this->fail('BLOCKED: DB verify không có seat_types.code = standard đang hoạt động.');
        }
        return (int) $id;
    }

    /** @return array<string,mixed> */
    private function roomRow(int $roomId): array
    {
        $statement = $this->authPdo()->prepare('SELECT * FROM rooms WHERE id = ?');
        $statement->execute([$roomId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "Phòng {$roomId} phải tồn tại.");
        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function seatRows(int $roomId): array
    {
        $statement = $this->authPdo()->prepare('SELECT * FROM seats WHERE room_id = ? ORDER BY row_index, col_index');
        $statement->execute([$roomId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function createPayload(int $cinemaId, array $overrides = []): array
    {
        return array_merge([
            'cinema_id' => (string) $cinemaId,
            'code' => 'NEW-' . strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Phòng mới',
            'row_count' => '3',
            'col_count' => '4',
        ], $overrides);
    }
}
