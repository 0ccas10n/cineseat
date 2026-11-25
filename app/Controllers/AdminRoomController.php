<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Legacy\Models\Room;
use App\Legacy\Models\Seat;
use App\Services\AdminRoomService;
use App\Services\RoomException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * API quản trị phòng (Task 5.3 batch 1): danh sách, chi tiết, tạo phòng kèm lưới ghế, sửa tên/mã.
 *
 * Quyền admin (và CSRF cho POST) đã được guard `/api/admin/` kiểm trước handler.
 * Controller chỉ kiểm hình dạng request (sai ⇒ 400) rồi chuyển chuỗi cho AdminRoomService;
 * nghiệp vụ (422/404/409) và transaction nằm ở service. Helper phân trang/thời gian/JSON theo
 * cùng hợp đồng AdminMovieController.
 */
final class AdminRoomController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    /** Token đồng thời đúng dạng `updated_at` mà detail trả về: UTC, đủ 6 chữ số microsecond. */
    private const UPDATED_AT_TOKEN_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6})Z\z/D';

    /** Trường không ghi được qua form: gửi kèm là lỗi request, không bỏ qua câm. */
    private const PROTECTED_FIELDS = [
        'id', 'layout_version', 'is_active', 'seat_type_id', 'seats', 'created_at', 'updated_at',
    ];
    /** Batch 1 không đổi rạp/kích thước khi sửa; gửi kèm là lỗi request. */
    private const UPDATE_ONLY_PROTECTED_FIELDS = ['cinema_id', 'row_count', 'col_count'];

    public function __construct(
        private readonly Room $rooms,
        private readonly AdminRoomService $service,
        private readonly Seat $seats
    ) {
    }

    public function index(Request $request): Response
    {
        try {
            $page = $this->positiveQueryInteger($request, 'page', 1);
            $perPage = $this->positiveQueryInteger($request, 'per_page', self::DEFAULT_PER_PAGE);
            if ($perPage > self::MAX_PER_PAGE || ($page - 1) > intdiv(PHP_INT_MAX, $perPage)) {
                throw new InvalidArgumentException('Pagination is outside the supported range.');
            }

            $rows = $this->rooms->findAdminPage($perPage + 1, ($page - 1) * $perPage);
            $hasMore = count($rows) > $perPage;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = array_map(fn(array $row): array => $this->adminListItem($row), $rows);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            error_log('[admin.rooms.index] failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => $hasMore,
            ],
        ]);
    }

    public function detail(Request $request): Response
    {
        try {
            $roomId = $this->positiveQueryInteger($request, 'room_id', null);
            $row = $this->rooms->findAdminById($roomId);
            if ($row === null) {
                return $this->jsonError(404, 'room_not_found');
            }
            $room = $this->adminDetailItem($row);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            error_log('[admin.rooms.detail] failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, ['ok' => true, 'room' => $room]);
    }

    /** Sơ đồ ghế của phòng (Task 5.3 batch 2): chỉ đọc. */
    public function seatMap(Request $request): Response
    {
        try {
            $roomId = $this->positiveQueryInteger($request, 'room_id', null);
            $row = $this->rooms->findAdminById($roomId);
            if ($row === null) {
                return $this->jsonError(404, 'room_not_found');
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
            $seatTypes = $this->seats->listSeatTypesByCodes(AdminRoomService::ASSIGNABLE_SEAT_TYPE_CODES);
            $seats = array_map(static fn(array $seat): array => [
                'id' => $seat['id'],
                'code' => $seat['code'],
                'row_label' => $seat['row_label'],
                'row_index' => $seat['row_index'],
                'col_index' => $seat['col_index'],
                'seat_type_code' => $seat['seat_type_code'],
                'is_active' => $seat['is_active'] === 1,
            ], $this->seats->findMapByRoom($roomId));
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            error_log('[admin.rooms.seat_map] failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, ['ok' => true, 'room' => $room, 'seat_types' => $seatTypes, 'seats' => $seats]);
    }

    public function create(Request $request): Response
    {
        try {
            $this->rejectFields($request, [...self::PROTECTED_FIELDS, 'room_id', 'expected_updated_at']);
            $result = $this->service->create($this->formFields($request, AdminRoomService::CREATE_FIELDS));
            $updatedAt = $this->utcToken($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (RoomException $e) {
            return $this->serviceError('create', $e, null);
        } catch (PDOException $e) {
            error_log('[admin.rooms.create] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.rooms.create] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(201, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'room_id' => $result['roomId'],
            'seat_count' => $result['seatCount'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function update(Request $request): Response
    {
        $roomId = null;
        try {
            $this->rejectFields($request, [...self::PROTECTED_FIELDS, ...self::UPDATE_ONLY_PROTECTED_FIELDS]);
            $roomId = $this->positivePostInteger($request, 'room_id');
            $result = $this->service->update(
                $roomId,
                $this->expectedUpdatedAt($request),
                $this->formFields($request, AdminRoomService::UPDATE_FIELDS)
            );
            // null chỉ khi `unchanged` trên dòng legacy: cùng biểu diễn với detail.
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (RoomException $e) {
            return $this->serviceError('update', $e, $roomId);
        } catch (PDOException $e) {
            error_log('[admin.rooms.update] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.rooms.update] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'room_id' => $result['roomId'],
            'updated_at' => $updatedAt,
        ]);
    }

    /** Đổi loại / khóa / mở ghế theo lô (Task 5.3 batch 2). */
    public function updateSeats(Request $request): Response
    {
        $roomId = null;
        try {
            // Sơ đồ ghế không đổi phòng/kích thước/mã/tên: gửi kèm là lỗi request, không bỏ qua câm.
            $this->rejectFields($request, [...self::PROTECTED_FIELDS, ...self::UPDATE_ONLY_PROTECTED_FIELDS, 'code', 'name']);
            $roomId = $this->positivePostInteger($request, 'room_id');
            $action = $request->getPost('action');
            if (!is_string($action) || !in_array($action, AdminRoomService::SEAT_ACTIONS, true)) {
                throw new InvalidArgumentException('action không hợp lệ.');
            }
            // `seat_type_code` chỉ đi kèm `set_type`; nội dung mã do service kiểm (⇒ 422).
            $seatTypeCode = $request->getPost('seat_type_code');
            $hasSeatTypeCode = array_key_exists('seat_type_code', $request->getPostParams());
            if (($hasSeatTypeCode && !is_string($seatTypeCode)) || ($hasSeatTypeCode && $action !== 'set_type')) {
                throw new InvalidArgumentException('seat_type_code chỉ là chuỗi và chỉ dùng với set_type.');
            }
            $result = $this->service->updateSeats(
                $roomId,
                $this->expectedUpdatedAt($request),
                $action,
                $this->seatIds($request->getPost('seat_ids')),
                is_string($seatTypeCode) ? $seatTypeCode : null
            );
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (RoomException $e) {
            return $this->serviceError('update_seats', $e, $roomId);
        } catch (PDOException $e) {
            error_log('[admin.rooms.update_seats] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.rooms.update_seats] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'room_id' => $result['roomId'],
            'changed_count' => $result['changedCount'],
            'updated_at' => $updatedAt,
        ]);
    }

    /**
     * `seat_ids[]` là mảng chuỗi id dương.
     *
     * @return list<int>
     */
    private function seatIds(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw new InvalidArgumentException('seat_ids phải là mảng không rỗng.');
        }
        // Trần một phòng; chặn ở đây để mảng lớn không xuống tới SQL.
        if (count($value) > AdminRoomService::MAX_ROWS * AdminRoomService::MAX_COLS) {
            throw new InvalidArgumentException('seat_ids vượt số ghế tối đa của một phòng.');
        }
        $ids = [];
        foreach ($value as $id) {
            $parsed = is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1 ? filter_var($id, FILTER_VALIDATE_INT) : false;
            if ($parsed === false) {
                throw new InvalidArgumentException('seat_ids chỉ gồm id số nguyên dương.');
            }
            $ids[] = $parsed;
        }
        return $ids;
    }

    private function serviceError(string $action, RoomException $e, ?int $roomId): Response
    {
        return match ($e->reason()) {
            RoomException::INVALID_INPUT => $this->json(422, [
                'ok' => false,
                'error' => 'invalid_room',
                'field' => (string) ($e->context()['field'] ?? ''),
            ]),
            RoomException::NOT_FOUND => $this->jsonError(404, 'room_not_found'),
            RoomException::STALE => $this->jsonError(409, 'stale_room'),
            RoomException::CODE_CONFLICT => $this->jsonError(409, 'room_code_conflict'),
            RoomException::SEAT_TYPE_UNAVAILABLE => $this->jsonError(409, 'seat_type_unavailable'),
            RoomException::INCONSISTENT_STATE => $this->jsonError(409, 'inconsistent_room_state'),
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

        return $this->json(503, $payload);
    }

    private function serviceUnavailable(string $action, RoomException $e): Response
    {
        error_log("[admin.rooms.{$action}] service unavailable: " . ExceptionSummary::of($e));
        return $this->jsonError(503, 'service_unavailable');
    }

    /** @param list<string> $fields */
    private function rejectFields(Request $request, array $fields): void
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $request->getPostParams())) {
                throw new InvalidArgumentException("{$field} không ghi được qua API này.");
            }
        }
    }

    /**
     * Mọi trường form phải có mặt và là chuỗi; nội dung do service kiểm.
     *
     * @param list<string> $names
     * @return array<string,string>
     */
    private function formFields(Request $request, array $names): array
    {
        $fields = [];
        foreach ($names as $field) {
            $value = $request->getPost($field);
            if (!is_string($value)) {
                throw new InvalidArgumentException("{$field} must be a string.");
            }
            $fields[$field] = $value;
        }
        return $fields;
    }

    private function positivePostInteger(Request $request, string $field): int
    {
        $value = $request->getPost($field);
        if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be a positive integer.");
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException("{$field} is outside the supported integer range.");
        }
        return $parsed;
    }

    /**
     * Chuỗi rỗng ⇔ detail trả `updated_at: null`; còn lại phải đúng dạng UTC 6 chữ số.
     * Trả token dạng DATETIME(6) `Y-m-d H:i:s.uuuuuu` cho service.
     */
    private function expectedUpdatedAt(Request $request): ?string
    {
        $value = $request->getPost('expected_updated_at');
        if (!is_string($value)) {
            throw new InvalidArgumentException('expected_updated_at is required.');
        }
        if ($value === '') {
            return null;
        }

        $parts = [];
        if (preg_match(self::UPDATED_AT_TOKEN_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException('expected_updated_at must be the updated_at value returned by detail.');
        }
        $token = $parts['date'] . ' ' . $parts['time'];
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $token, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i:s.u') !== $token
        ) {
            throw new InvalidArgumentException('expected_updated_at must be the updated_at value returned by detail.');
        }
        return $token;
    }

    private function utcToken(string $token): string
    {
        $formatted = $this->nullableUtcDateTime($token);
        if ($formatted === null) {
            throw new RuntimeException('Token updated_at bị thiếu.');
        }
        return $formatted;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function adminListItem(array $row): array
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

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function adminDetailItem(array $row): array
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

    private function positiveQueryInteger(Request $request, string $field, ?int $default): int
    {
        $value = $request->getQuery($field);
        if ($value === null) {
            if ($default === null) {
                throw new InvalidArgumentException("{$field} is required.");
            }
            return $default;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be a positive integer.");
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException("{$field} is outside the supported integer range.");
        }
        return $parsed;
    }

    private function nullableUtcDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new RuntimeException('UTC datetime has an unexpected type.');
        }

        $utc = new DateTimeZone('UTC');
        foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
            $dateTime = DateTimeImmutable::createFromFormat($format, $value, $utc);
            $errors = DateTimeImmutable::getLastErrors();
            if ($dateTime !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $dateTime->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
            }
        }

        throw new RuntimeException('UTC datetime has an unexpected format.');
    }

    private function jsonError(int $status, string $error): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error]);
    }

    /** @param array<string,mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }
}
