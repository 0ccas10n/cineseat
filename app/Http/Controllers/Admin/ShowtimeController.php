<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Support\ExceptionSummary;
use App\Http\Requests\Admin\DashboardRequest;
use App\Http\Requests\Admin\PaginationRequest;
use App\Http\Requests\Admin\ShowtimeCreateRequest;
use App\Http\Requests\Admin\ShowtimeDetailRequest;
use App\Http\Requests\Admin\ShowtimeTargetRequest;
use App\Http\Requests\Admin\ShowtimeUpdateRequest;
use App\Http\Responses\AdminResponses;
use App\Services\Admin\AdminDashboard;
use App\Services\CancelShowtimeException;
use App\Services\CreateShowtimeException;
use App\Services\Pricing\IndeterminatePriceException;
use App\Services\PublishException;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use App\Services\ShowtimeQueries;
use App\Services\ShowtimeUpdater;
use App\Services\UpdateShowtimeException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * JSON quản trị suất chiếu. Quyền và CSRF do AdminGate kiểm; input do FormRequest parse; nghiệp vụ
 * nằm ở service. Mã lỗi công khai cố định, log chỉ ghi tóm tắt đã che.
 */
final class ShowtimeController
{
    use FormatsAdminValues;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(PaginationRequest $request): Response
    {
        $page = $request->page();
        $perPage = $request->perPage();
        try {
            $rows = (new ShowtimeQueries($this->connection))->adminPage($perPage + 1, ($page - 1) * $perPage);
            $hasMore = count($rows) > $perPage;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = array_map(fn (array $row): array => $this->listItem($row), $rows);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            return $this->unexpected('index', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'items' => $items,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'has_more' => $hasMore],
        ]);
    }

    /**
     * Lịch một ngày giờ rạp cho lưới 08:00–02:00: phòng của rạp và các suất chiếm phòng từ 00:00 ngày đó tới
     * 02:00 hôm sau (kể cả suất bắt đầu hôm trước còn lấn sang).
     */
    public function day(DashboardRequest $request, AdminDashboard $dashboard): Response
    {
        try {
            $cinemas = $dashboard->cinemas();
            $cinema = $request->cinemaId() === null
                ? ($cinemas[0] ?? null)
                : (array_column($cinemas, null, 'id')[$request->cinemaId()] ?? null);
            if ($cinema === null && $request->cinemaId() !== null) {
                return AdminResponses::jsonError(404, 'cinema_not_found')->header('Cache-Control', 'no-store');
            }
            $date = $cinema === null ? null : $request->day() ?? $dashboard->today($cinema['timezone']);
            $rooms = [];
            $items = [];
            if ($cinema !== null) {
                $queries = new ShowtimeQueries($this->connection);
                [$from, $nextMidnight] = $dashboard->dayBounds($cinema['timezone'], $date);
                $to = (new DateTimeImmutable($nextMidnight, new DateTimeZone('UTC')))->modify('+2 hours')
                    ->format('Y-m-d H:i:s.u');
                $items = array_map(fn (array $row): array => $this->listItem($row),
                    $queries->adminDay($cinema['id'], $from, $to));
                $rooms = $queries->adminCinemaRooms($cinema['id'], array_values(array_unique(array_column($items, 'room_id'))));
            }
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            return $this->unexpected('day', $e)->header('Cache-Control', 'no-store');
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'cinemas' => $cinemas,
            'cinema_id' => $cinema['id'] ?? null,
            'date' => $date,
            'rooms' => $rooms,
            'items' => $items,
        ])->header('Cache-Control', 'no-store');
    }

    public function detail(ShowtimeDetailRequest $request): Response
    {
        try {
            $row = (new ShowtimeQueries($this->connection))->adminDetail($request->showtimeId());
            if ($row === null) {
                return AdminResponses::jsonError(404, 'showtime_not_found');
            }
            $showtime = $this->detailItem($row);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            return $this->unexpected('detail', $e);
        }

        return AdminResponses::json(200, ['ok' => true, 'showtime' => $showtime]);
    }

    public function create(ShowtimeCreateRequest $request): Response
    {
        try {
            $showtimeId = (new ShowtimeCreator($this->connection))->createDraft(
                $request->movieId(),
                $request->roomId(),
                $request->startsAt(),
                $request->salesOpenAt(),
                $request->salesCloseAt(),
                $request->screeningFormat(),
                $request->screeningLanguage(),
                $request->cleanupMinutes()
            );
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(422, 'invalid_request');
        } catch (CreateShowtimeException $e) {
            return $this->creatorError($e);
        } catch (Throwable $e) {
            return $this->unexpected('create', $e);
        }

        return AdminResponses::json(201, ['ok' => true, 'showtime_id' => $showtimeId, 'status' => 'draft']);
    }

    public function publish(ShowtimeTargetRequest $request): Response
    {
        try {
            $result = (new ShowtimePublisher($this->connection))->publish($request->showtimeId());
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(422, 'invalid_request');
        } catch (PublishException $e) {
            return $this->publisherError($e);
        } catch (IndeterminatePriceException $e) {
            return $this->pricingError($e);
        } catch (Throwable $e) {
            return $this->unexpected('publish', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'showtime_id' => $result['showtimeId'],
            'status' => 'open',
            'total_seats' => $result['totalSeats'],
        ]);
    }

    public function cancel(ShowtimeTargetRequest $request): Response
    {
        $showtimeId = $request->showtimeId();
        try {
            $result = (new ShowtimeCanceller($this->connection))->cancel($showtimeId);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(422, 'invalid_request');
        } catch (CancelShowtimeException $e) {
            return $this->cancellerError($e, $showtimeId);
        } catch (Throwable $e) {
            return $this->unexpected('cancel', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'showtime_id' => $result['showtimeId'],
            'status' => 'cancelled',
        ]);
    }

    public function update(ShowtimeUpdateRequest $request): Response
    {
        $showtimeId = $request->showtimeId();
        try {
            $result = (new ShowtimeUpdater($this->connection))->updateDraft(
                $showtimeId,
                $request->token(),
                $request->startsAt(),
                $request->salesOpenAt(),
                $request->salesCloseAt(),
                $request->screeningFormat(),
                $request->screeningLanguage(),
                $request->cleanupMinutes()
            );
            $updatedAt = $this->utcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(422, 'invalid_request');
        } catch (UpdateShowtimeException $e) {
            return $this->updaterError($e, $showtimeId);
        } catch (Throwable $e) {
            return $this->unexpected('update', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'showtime_id' => $result['showtimeId'],
            'status' => 'draft',
            'updated_at' => $updatedAt,
        ]);
    }

    private function updaterError(UpdateShowtimeException $e, int $showtimeId): Response
    {
        return match ($e->reason()) {
            UpdateShowtimeException::INVALID_INPUT,
            UpdateShowtimeException::INVALID_TIME_WINDOW,
            UpdateShowtimeException::STARTS_IN_PAST,
            UpdateShowtimeException::MOVIE_NOT_FOUND,
            UpdateShowtimeException::MOVIE_NOT_PUBLISHED,
            UpdateShowtimeException::ROOM_INACTIVE,
            UpdateShowtimeException::CINEMA_INACTIVE => AdminResponses::jsonError(422, 'invalid_showtime'),
            UpdateShowtimeException::NOT_FOUND => AdminResponses::jsonError(404, 'showtime_not_found'),
            UpdateShowtimeException::NOT_EDITABLE => AdminResponses::jsonError(409, 'showtime_not_editable'),
            UpdateShowtimeException::STALE => AdminResponses::jsonError(409, 'stale_showtime'),
            UpdateShowtimeException::ROOM_CHANGED => AdminResponses::jsonError(409, 'room_changed'),
            UpdateShowtimeException::ROOM_BUSY => AdminResponses::jsonError(409, 'room_busy'),
            UpdateShowtimeException::INCONSISTENT_STATE => AdminResponses::jsonError(409, 'inconsistent_showtime_state'),
            UpdateShowtimeException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown('update', $e, $showtimeId),
            // CALLER_TRANSACTION, TRANSACTION_BEGIN_FAILED, TRANSACTION_CLOSE_FAILED, ROLLBACK_FAILED và lý do lạ.
            default => $this->serviceUnavailable('update', 'updater', $e),
        };
    }

    private function creatorError(CreateShowtimeException $e): Response
    {
        return match ($e->reason()) {
            CreateShowtimeException::ROOM_BUSY => AdminResponses::jsonError(409, 'room_busy'),
            CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown(
                'create',
                $e,
                $e->context()['showtime_id'] ?? null
            ),
            CreateShowtimeException::CALLER_TRANSACTION => $this->serviceUnavailable('create', 'creator', $e),
            default => AdminResponses::jsonError(422, 'invalid_showtime'),
        };
    }

    private function publisherError(PublishException $e): Response
    {
        return match ($e->reason()) {
            PublishException::NOT_FOUND => AdminResponses::jsonError(404, 'showtime_not_found'),
            PublishException::INCONSISTENT_STATE => AdminResponses::jsonError(409, 'inconsistent_showtime_state'),
            PublishException::ROOM_CHANGED => AdminResponses::jsonError(409, 'room_changed'),
            PublishException::ROOM_BUSY => AdminResponses::jsonError(409, 'room_busy'),
            PublishException::MOVIE_NOT_PUBLISHED => AdminResponses::jsonError(409, 'movie_not_published'),
            PublishException::CINEMA_INACTIVE => AdminResponses::jsonError(409, 'cinema_inactive'),
            PublishException::ROOM_INACTIVE => AdminResponses::jsonError(409, 'room_inactive'),
            PublishException::STARTS_IN_PAST => AdminResponses::jsonError(409, 'starts_in_past'),
            PublishException::INVALID_TIME_WINDOW => AdminResponses::jsonError(409, 'invalid_time_window'),
            PublishException::NO_SEATS => AdminResponses::jsonError(409, 'no_seats'),
            PublishException::NO_ACTIVE_SEAT => AdminResponses::jsonError(409, 'no_active_seat'),
            PublishException::INVALID_ROW_MAPPING => AdminResponses::jsonError(409, 'invalid_row_mapping'),
            PublishException::SEAT_TYPE_INACTIVE => AdminResponses::jsonError(409, 'seat_type_inactive'),
            PublishException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown(
                'publish',
                $e,
                $e->context()['showtime_id'] ?? null
            ),
            PublishException::CALLER_TRANSACTION => $this->serviceUnavailable('publish', 'publisher', $e),
            default => AdminResponses::jsonError(409, 'showtime_not_publishable'),
        };
    }

    private function pricingError(IndeterminatePriceException $e): Response
    {
        $error = match ($e->reason()) {
            IndeterminatePriceException::MISSING => 'price_missing',
            IndeterminatePriceException::TIE => 'price_conflict',
            IndeterminatePriceException::BROKEN_RULE => 'invalid_price_rule',
            default => 'pricing_indeterminate',
        };

        return AdminResponses::jsonError(409, $error);
    }

    private function cancellerError(CancelShowtimeException $e, int $showtimeId): Response
    {
        return match ($e->reason()) {
            CancelShowtimeException::NOT_FOUND => AdminResponses::jsonError(404, 'showtime_not_found'),
            CancelShowtimeException::ROOM_CHANGED => AdminResponses::jsonError(409, 'room_changed'),
            CancelShowtimeException::NOT_CANCELLABLE => AdminResponses::jsonError(409, 'showtime_not_cancellable'),
            CancelShowtimeException::INCONSISTENT_STATE => AdminResponses::jsonError(409, 'inconsistent_showtime_state'),
            CancelShowtimeException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown('cancel', $e, $showtimeId),
            // CALLER_TRANSACTION, TRANSACTION_CLOSE_FAILED, ROLLBACK_FAILED và lý do lạ.
            default => $this->serviceUnavailable('cancel', 'canceller', $e),
        };
    }

    /** Chưa biết đã ghi hay chưa: trả id ứng viên (nếu có) để đối chiếu, không tự retry. */
    private function commitOutcomeUnknown(string $action, Throwable $e, mixed $showtimeId): Response
    {
        error_log("[admin.showtimes.{$action}] commit outcome unknown: " . ExceptionSummary::of($e));
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        if (is_int($showtimeId) && $showtimeId > 0) {
            $payload['showtime_id'] = $showtimeId;
        }

        return AdminResponses::json(503, $payload);
    }

    private function serviceUnavailable(string $action, string $service, Throwable $e): Response
    {
        error_log("[admin.showtimes.{$action}] {$service} unavailable: " . ExceptionSummary::of($e));

        return AdminResponses::jsonError(503, 'service_unavailable');
    }

    private function unexpected(string $action, Throwable $e): Response
    {
        $kind = $e instanceof PDOException ? 'persistence failure' : 'unexpected failure';
        error_log("[admin.showtimes.{$action}] {$kind}: " . ExceptionSummary::of($e));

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
            'movie_id' => (int) $row['movie_id'],
            'movie_title_snapshot' => (string) $row['movie_title_snapshot'],
            'room_id' => (int) $row['room_id'],
            'cinema_name' => (string) $row['cinema_name'],
            'room_code' => (string) $row['room_code'],
            'starts_at' => $this->utcDateTime($row['starts_at']),
            'ends_at' => $this->utcDateTime($row['ends_at']),
            'occupied_until' => $this->utcDateTime($row['occupied_until']),
            'sales_open_at' => $this->nullableUtcDateTime($row['sales_open_at']),
            'sales_close_at' => $this->nullableUtcDateTime($row['sales_close_at']),
            'format' => (string) $row['format'],
            'language' => (string) $row['language'],
            'status' => (string) $row['status'],
            'updated_at' => $this->nullableUtcDateTime($row['updated_at']),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function detailItem(array $row): array
    {
        $item = $this->listItem($row);
        $item['duration_minutes_snapshot'] = $this->requiredDatabaseInteger($row['duration_minutes_snapshot'] ?? null);
        $item['cleanup_minutes'] = $this->requiredDatabaseInteger($row['cleanup_minutes'] ?? null);
        $item['layout_version'] = $this->requiredDatabaseInteger($row['layout_version'] ?? null);
        $item['created_at'] = $this->nullableUtcDateTime($row['created_at'] ?? null);

        return $item;
    }

    private function requiredDatabaseInteger(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) !== 1) {
            throw new RuntimeException('Required database integer has an unexpected value.');
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new RuntimeException('Required database integer is outside the supported range.');
        }

        return $parsed;
    }
}
