<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Database;
use App\Core\ExceptionSummary;
use App\Http\Requests\Admin\PaginationRequest;
use App\Http\Requests\Admin\RoomCreateRequest;
use App\Http\Requests\Admin\RoomDetailRequest;
use App\Http\Requests\Admin\RoomSeatUpdateRequest;
use App\Http\Requests\Admin\RoomUpdateRequest;
use App\Http\Responses\AdminResponses;
use App\Legacy\Models\Room;
use App\Legacy\Models\Seat;
use App\Services\AdminRoomService;
use App\Services\RoomException;
use Illuminate\Http\Response;
use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * JSON quản trị phòng và sơ đồ ghế. Quyền và CSRF do AdminGate kiểm; input do FormRequest parse;
 * service sở hữu transaction. Mã lỗi công khai cố định, log chỉ ghi tóm tắt đã che.
 * shortcut: còn dùng model PDO và service trên `Database`, viết lại ở Task 7 của P6.
 */
final class RoomController
{
    use FormatsAdminValues;

    public function __construct(private readonly Database $database)
    {
    }

    public function index(PaginationRequest $request): Response
    {
        $page = $request->page();
        $perPage = $request->perPage();
        try {
            $rows = (new Room($this->database))->findAdminPage($perPage + 1, ($page - 1) * $perPage);
            $hasMore = count($rows) > $perPage;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = array_map(fn (array $row): array => $this->listItem($row), $rows);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            return $this->readFailure('index', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'items' => $items,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'has_more' => $hasMore],
        ]);
    }

    public function detail(RoomDetailRequest $request): Response
    {
        try {
            $row = (new Room($this->database))->findAdminById($request->roomId());
            if ($row === null) {
                return AdminResponses::jsonError(404, 'room_not_found');
            }
            $room = $this->detailItem($row);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            return $this->readFailure('detail', $e);
        }

        return AdminResponses::json(200, ['ok' => true, 'room' => $room]);
    }

    /** Sơ đồ ghế của phòng: chỉ đọc. */
    public function seatMap(RoomDetailRequest $request): Response
    {
        $roomId = $request->roomId();
        try {
            $row = (new Room($this->database))->findAdminById($roomId);
            if ($row === null) {
                return AdminResponses::jsonError(404, 'room_not_found');
            }
            $room = [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'row_count' => (int) $row['row_count'],
                'col_count' => (int) $row['col_count'],
                'layout_version' => (int) $row['layout_version'],
                'updated_at' => $this->nullableUtcDateTime($row['updated_at']),
            ];
            $seatModel = new Seat($this->database);
            $seatTypes = $seatModel->listSeatTypesByCodes(AdminRoomService::ASSIGNABLE_SEAT_TYPE_CODES);
            $seats = array_map(static fn (array $seat): array => [
                'id' => $seat['id'],
                'code' => $seat['code'],
                'row_label' => $seat['row_label'],
                'row_index' => $seat['row_index'],
                'col_index' => $seat['col_index'],
                'seat_type_code' => $seat['seat_type_code'],
                'is_active' => $seat['is_active'] === 1,
            ], $seatModel->findMapByRoom($roomId));
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            return $this->readFailure('seat_map', $e);
        }

        return AdminResponses::json(200, ['ok' => true, 'room' => $room, 'seat_types' => $seatTypes, 'seats' => $seats]);
    }

    public function create(RoomCreateRequest $request): Response
    {
        try {
            $result = $this->service()->create($request->fields());
            $updatedAt = $this->utcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (RoomException $e) {
            return $this->serviceError('create', $e, null);
        } catch (Throwable $e) {
            return $this->writeFailure('create', $e);
        }

        return AdminResponses::json(201, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'room_id' => $result['roomId'],
            'seat_count' => $result['seatCount'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function update(RoomUpdateRequest $request): Response
    {
        $roomId = $request->roomId();
        try {
            $result = $this->service()->update($roomId, $request->token(), $request->fields());
            // null chỉ khi `unchanged` trên dòng legacy: cùng biểu diễn với detail.
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (RoomException $e) {
            return $this->serviceError('update', $e, $roomId);
        } catch (Throwable $e) {
            return $this->writeFailure('update', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'room_id' => $result['roomId'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function updateSeats(RoomSeatUpdateRequest $request): Response
    {
        $roomId = $request->roomId();
        try {
            $result = $this->service()->updateSeats(
                $roomId,
                $request->token(),
                $request->action(),
                $request->seatIds(),
                $request->seatTypeCode()
            );
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (RoomException $e) {
            return $this->serviceError('update_seats', $e, $roomId);
        } catch (Throwable $e) {
            return $this->writeFailure('update_seats', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'room_id' => $result['roomId'],
            'changed_count' => $result['changedCount'],
            'updated_at' => $updatedAt,
        ]);
    }

    private function service(): AdminRoomService
    {
        return new AdminRoomService($this->database);
    }

    private function serviceError(string $action, RoomException $e, ?int $roomId): Response
    {
        return match ($e->reason()) {
            RoomException::INVALID_INPUT => AdminResponses::json(422, [
                'ok' => false,
                'error' => 'invalid_room',
                'field' => (string) ($e->context()['field'] ?? ''),
            ]),
            RoomException::NOT_FOUND => AdminResponses::jsonError(404, 'room_not_found'),
            RoomException::STALE => AdminResponses::jsonError(409, 'stale_room'),
            RoomException::CODE_CONFLICT => AdminResponses::jsonError(409, 'room_code_conflict'),
            RoomException::SEAT_TYPE_UNAVAILABLE => AdminResponses::jsonError(409, 'seat_type_unavailable'),
            RoomException::INCONSISTENT_STATE => AdminResponses::jsonError(409, 'inconsistent_room_state'),
            RoomException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown($action, $e, $roomId),
            // CALLER_TRANSACTION, TRANSACTION_BEGIN_FAILED, TRANSACTION_CLOSE_FAILED, ROLLBACK_FAILED và lý do lạ.
            default => $this->serviceUnavailable($action, $e),
        };
    }

    /** Chưa biết đã ghi hay chưa: trả id ứng viên (nếu có) để đối chiếu, không tự retry. */
    private function commitOutcomeUnknown(string $action, RoomException $e, ?int $roomId): Response
    {
        error_log("[admin.rooms.{$action}] commit outcome unknown: " . ExceptionSummary::of($e));
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        $candidateId = $roomId ?? ($e->context()['room_id'] ?? null);
        if (is_int($candidateId) && $candidateId > 0) {
            $payload['room_id'] = $candidateId;
        }

        return AdminResponses::json(503, $payload);
    }

    private function serviceUnavailable(string $action, RoomException $e): Response
    {
        error_log("[admin.rooms.{$action}] service unavailable: " . ExceptionSummary::of($e));

        return AdminResponses::jsonError(503, 'service_unavailable');
    }

    private function readFailure(string $action, Throwable $e): Response
    {
        error_log("[admin.rooms.{$action}] failure: " . ExceptionSummary::of($e));

        return AdminResponses::jsonError(503, 'service_unavailable');
    }

    private function writeFailure(string $action, Throwable $e): Response
    {
        $kind = $e instanceof PDOException ? 'persistence failure' : 'unexpected failure';
        error_log("[admin.rooms.{$action}] {$kind}: " . ExceptionSummary::of($e));

        return AdminResponses::jsonError(503, 'service_unavailable');
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function listItem(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'cinema_name' => (string) $row['cinema_name'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'row_count' => (int) $row['row_count'],
            'col_count' => (int) $row['col_count'],
            'seat_count' => (int) $row['seat_count'],
            'is_active' => (int) $row['is_active'] === 1,
            'updated_at' => $this->nullableUtcDateTime($row['updated_at']),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function detailItem(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'cinema_id' => (int) $row['cinema_id'],
            'cinema_code' => (string) $row['cinema_code'],
            'cinema_name' => (string) $row['cinema_name'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'row_count' => (int) $row['row_count'],
            'col_count' => (int) $row['col_count'],
            'layout_version' => (int) $row['layout_version'],
            'is_active' => (int) $row['is_active'] === 1,
            'seat_count' => (int) $row['seat_count'],
            'active_seat_count' => (int) $row['active_seat_count'],
            'created_at' => $this->nullableUtcDateTime($row['created_at']),
            'updated_at' => $this->nullableUtcDateTime($row['updated_at']),
        ];
    }
}
