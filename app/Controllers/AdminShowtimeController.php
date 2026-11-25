<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Legacy\Models\Showtime;
use App\Services\CancelShowtimeException;
use App\Services\CreateShowtimeException;
use App\Services\Pricing\IndeterminatePriceException;
use App\Services\PublishException;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use App\Services\ShowtimeUpdater;
use App\Services\UpdateShowtimeException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Chuyển request quản trị thành lời gọi tạo/sửa/publish/cancel suất; nghiệp vụ nằm ở service.
 */
final class AdminShowtimeController
{
    private const RFC3339_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2})'
        . '(?:\.(?<fraction>[0-9]{1,6}))?'
        . '(?<offset>Z|[+-][0-9]{2}:[0-9]{2})\z/D';
    private const RFC3339_BASE_FORMAT = 'Y-m-d\TH:i:s';

    /** Token đồng thời đúng dạng `updated_at` mà detail trả về: UTC, đủ 6 chữ số microsecond. */
    private const UPDATED_AT_TOKEN_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6})Z\z/D';

    /** Update thay toàn bộ sáu trường lịch; gửi kèm trường bất biến là lỗi request, không bỏ qua câm. */
    private const UPDATE_IMMUTABLE_FIELDS = [
        'id', 'movie_id', 'room_id', 'status', 'movie_title_snapshot',
        'duration_minutes_snapshot', 'layout_version', 'created_at', 'updated_at',
        'ends_at', 'occupied_until',
    ];

    public function __construct(
        private readonly ShowtimeCreator $creator,
        private readonly ShowtimePublisher $publisher,
        private readonly Showtime $showtimes,
        private readonly ShowtimeCanceller $canceller,
        private readonly ShowtimeUpdater $updater
    ) {
    }

    public function index(Request $request): Response
    {
        try {
            $page = $this->positiveQueryInteger($request, 'page', 1);
            $perPage = $this->positiveQueryInteger($request, 'per_page', 20);
            if ($perPage > 100 || ($page - 1) > intdiv(PHP_INT_MAX, $perPage)) {
                throw new InvalidArgumentException('Pagination is outside the supported range.');
            }

            $rows = $this->showtimes->findAdminPage($perPage + 1, ($page - 1) * $perPage);
            $hasMore = count($rows) > $perPage;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = array_map(fn(array $row): array => $this->adminListItem($row), $rows);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (PDOException $e) {
            error_log('[admin.showtimes.index] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.index] unexpected failure: ' . ExceptionSummary::of($e));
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
            $showtimeId = $this->positiveQueryInteger($request, 'showtime_id');
            $row = $this->showtimes->findAdminById($showtimeId);
            if ($row === null) {
                return $this->jsonError(404, 'showtime_not_found');
            }
            $showtime = $this->adminDetailItem($row);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (PDOException $e) {
            error_log('[admin.showtimes.detail] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.detail] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'showtime' => $showtime,
        ]);
    }

    public function create(Request $request): Response
    {
        try {
            $showtimeId = $this->creator->createDraft(
                $this->integer($request, 'movie_id'),
                $this->integer($request, 'room_id'),
                $this->dateTime($request, 'starts_at'),
                $this->dateTime($request, 'sales_open_at'),
                $this->dateTime($request, 'sales_close_at'),
                $this->string($request, 'format'),
                $this->string($request, 'language'),
                $this->integer($request, 'cleanup_minutes')
            );
        } catch (InvalidArgumentException) {
            return $this->jsonError(422, 'invalid_request');
        } catch (CreateShowtimeException $e) {
            return $this->creatorError($e);
        } catch (PDOException $e) {
            error_log('[admin.showtimes.create] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.create] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(201, [
            'ok' => true,
            'showtime_id' => $showtimeId,
            'status' => 'draft',
        ]);
    }

    public function publish(Request $request): Response
    {
        try {
            $showtimeId = $this->positiveInteger($request, 'showtime_id');
            $result = $this->publisher->publish($showtimeId);
        } catch (InvalidArgumentException) {
            return $this->jsonError(422, 'invalid_request');
        } catch (PublishException $e) {
            return $this->publisherError($e);
        } catch (IndeterminatePriceException $e) {
            return $this->pricingError($e);
        } catch (PDOException $e) {
            error_log('[admin.showtimes.publish] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.publish] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'showtime_id' => $result['showtimeId'],
            'status' => 'open',
            'total_seats' => $result['totalSeats'],
        ]);
    }

    public function cancel(Request $request): Response
    {
        try {
            $showtimeId = $this->positiveInteger($request, 'showtime_id');
            $result = $this->canceller->cancel($showtimeId);
        } catch (InvalidArgumentException) {
            return $this->jsonError(422, 'invalid_request');
        } catch (CancelShowtimeException $e) {
            return $this->cancellerError($e, $showtimeId);
        } catch (PDOException $e) {
            error_log('[admin.showtimes.cancel] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.cancel] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'showtime_id' => $result['showtimeId'],
            'status' => 'cancelled',
        ]);
    }

    public function update(Request $request): Response
    {
        $showtimeId = null;
        try {
            foreach (self::UPDATE_IMMUTABLE_FIELDS as $field) {
                if (array_key_exists($field, $request->getPostParams())) {
                    throw new InvalidArgumentException("{$field} không sửa được qua API này.");
                }
            }
            $showtimeId = $this->positiveInteger($request, 'showtime_id');
            $result = $this->updater->updateDraft(
                $showtimeId,
                $this->updatedAtToken($request, 'expected_updated_at'),
                $this->dateTime($request, 'starts_at'),
                $this->dateTime($request, 'sales_open_at'),
                $this->dateTime($request, 'sales_close_at'),
                $this->string($request, 'format'),
                $this->string($request, 'language'),
                $this->integer($request, 'cleanup_minutes')
            );
            $updatedAt = $this->utcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return $this->jsonError(422, 'invalid_request');
        } catch (UpdateShowtimeException $e) {
            return $this->updaterError($e, $showtimeId);
        } catch (PDOException $e) {
            error_log('[admin.showtimes.update] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.update] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'showtime_id' => $result['showtimeId'],
            'status' => 'draft',
            'updated_at' => $updatedAt,
        ]);
    }

    private function updaterError(UpdateShowtimeException $e, ?int $showtimeId): Response
    {
        return match ($e->reason()) {
            UpdateShowtimeException::INVALID_INPUT,
            UpdateShowtimeException::INVALID_TIME_WINDOW,
            UpdateShowtimeException::STARTS_IN_PAST,
            UpdateShowtimeException::MOVIE_NOT_FOUND,
            UpdateShowtimeException::MOVIE_NOT_PUBLISHED,
            UpdateShowtimeException::ROOM_INACTIVE,
            UpdateShowtimeException::CINEMA_INACTIVE => $this->jsonError(422, 'invalid_showtime'),
            UpdateShowtimeException::NOT_FOUND => $this->jsonError(404, 'showtime_not_found'),
            UpdateShowtimeException::NOT_EDITABLE => $this->jsonError(409, 'showtime_not_editable'),
            UpdateShowtimeException::STALE => $this->jsonError(409, 'stale_showtime'),
            UpdateShowtimeException::ROOM_CHANGED => $this->jsonError(409, 'room_changed'),
            UpdateShowtimeException::ROOM_BUSY => $this->jsonError(409, 'room_busy'),
            UpdateShowtimeException::INCONSISTENT_STATE => $this->jsonError(409, 'inconsistent_showtime_state'),
            UpdateShowtimeException::COMMIT_OUTCOME_UNKNOWN => $this->updateCommitOutcomeUnknown($e, $showtimeId),
            default => $this->updaterUnavailable($e),
        };
    }

    private function updateCommitOutcomeUnknown(UpdateShowtimeException $e, ?int $showtimeId): Response
    {
        error_log('[admin.showtimes.update] commit outcome unknown: ' . ExceptionSummary::of($e));
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        if ($showtimeId !== null) {
            $payload['showtime_id'] = $showtimeId;
        }

        return $this->json(503, $payload);
    }

    /** CALLER_TRANSACTION, TRANSACTION_BEGIN_FAILED, TRANSACTION_CLOSE_FAILED, ROLLBACK_FAILED và lý do lạ. */
    private function updaterUnavailable(UpdateShowtimeException $e): Response
    {
        error_log('[admin.showtimes.update] updater unavailable: ' . ExceptionSummary::of($e));
        return $this->jsonError(503, 'service_unavailable');
    }

    private function creatorError(CreateShowtimeException $e): Response
    {
        return match ($e->reason()) {
            CreateShowtimeException::ROOM_BUSY => $this->jsonError(409, 'room_busy'),
            CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown($e),
            CreateShowtimeException::CALLER_TRANSACTION => $this->creatorUnavailable($e),
            default => $this->jsonError(422, 'invalid_showtime'),
        };
    }

    private function commitOutcomeUnknown(CreateShowtimeException $e): Response
    {
        error_log('[admin.showtimes.create] commit outcome unknown: ' . ExceptionSummary::of($e));
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        $candidateId = $e->context()['showtime_id'] ?? null;
        if (is_int($candidateId) && $candidateId > 0) {
            $payload['showtime_id'] = $candidateId;
        }

        return $this->json(503, $payload);
    }

    private function creatorUnavailable(CreateShowtimeException $e): Response
    {
        error_log('[admin.showtimes.create] creator unavailable: ' . ExceptionSummary::of($e));
        return $this->jsonError(503, 'service_unavailable');
    }

    private function publisherError(PublishException $e): Response
    {
        return match ($e->reason()) {
            PublishException::NOT_FOUND => $this->jsonError(404, 'showtime_not_found'),
            PublishException::INCONSISTENT_STATE => $this->jsonError(409, 'inconsistent_showtime_state'),
            PublishException::ROOM_CHANGED => $this->jsonError(409, 'room_changed'),
            PublishException::ROOM_BUSY => $this->jsonError(409, 'room_busy'),
            PublishException::MOVIE_NOT_PUBLISHED => $this->jsonError(409, 'movie_not_published'),
            PublishException::CINEMA_INACTIVE => $this->jsonError(409, 'cinema_inactive'),
            PublishException::ROOM_INACTIVE => $this->jsonError(409, 'room_inactive'),
            PublishException::STARTS_IN_PAST => $this->jsonError(409, 'starts_in_past'),
            PublishException::INVALID_TIME_WINDOW => $this->jsonError(409, 'invalid_time_window'),
            PublishException::NO_SEATS => $this->jsonError(409, 'no_seats'),
            PublishException::NO_ACTIVE_SEAT => $this->jsonError(409, 'no_active_seat'),
            PublishException::INVALID_ROW_MAPPING => $this->jsonError(409, 'invalid_row_mapping'),
            PublishException::SEAT_TYPE_INACTIVE => $this->jsonError(409, 'seat_type_inactive'),
            PublishException::COMMIT_OUTCOME_UNKNOWN => $this->publishCommitOutcomeUnknown($e),
            PublishException::CALLER_TRANSACTION => $this->publisherUnavailable($e),
            default => $this->jsonError(409, 'showtime_not_publishable'),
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

        return $this->jsonError(409, $error);
    }

    private function publishCommitOutcomeUnknown(PublishException $e): Response
    {
        error_log('[admin.showtimes.publish] commit outcome unknown: ' . ExceptionSummary::of($e));
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        $showtimeId = $e->context()['showtime_id'] ?? null;
        if (is_int($showtimeId) && $showtimeId > 0) {
            $payload['showtime_id'] = $showtimeId;
        }

        return $this->json(503, $payload);
    }

    private function publisherUnavailable(PublishException $e): Response
    {
        error_log('[admin.showtimes.publish] publisher unavailable: ' . ExceptionSummary::of($e));
        return $this->jsonError(503, 'service_unavailable');
    }

    private function cancellerError(CancelShowtimeException $e, int $showtimeId): Response
    {
        return match ($e->reason()) {
            CancelShowtimeException::NOT_FOUND => $this->jsonError(404, 'showtime_not_found'),
            CancelShowtimeException::ROOM_CHANGED => $this->jsonError(409, 'room_changed'),
            CancelShowtimeException::NOT_CANCELLABLE => $this->jsonError(409, 'showtime_not_cancellable'),
            CancelShowtimeException::INCONSISTENT_STATE => $this->jsonError(409, 'inconsistent_showtime_state'),
            CancelShowtimeException::COMMIT_OUTCOME_UNKNOWN => $this->cancelCommitOutcomeUnknown(
                $e,
                $showtimeId
            ),
            CancelShowtimeException::CALLER_TRANSACTION,
            CancelShowtimeException::TRANSACTION_CLOSE_FAILED,
            CancelShowtimeException::ROLLBACK_FAILED => $this->cancellerUnavailable($e),
            default => $this->cancellerUnavailable($e),
        };
    }

    private function cancelCommitOutcomeUnknown(CancelShowtimeException $e, int $showtimeId): Response
    {
        error_log('[admin.showtimes.cancel] commit outcome unknown: ' . ExceptionSummary::of($e));

        return $this->json(503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'showtime_id' => $showtimeId,
        ]);
    }

    private function cancellerUnavailable(CancelShowtimeException $e): Response
    {
        error_log('[admin.showtimes.cancel] canceller unavailable: ' . ExceptionSummary::of($e));
        return $this->jsonError(503, 'service_unavailable');
    }

    private function positiveInteger(Request $request, string $field): int
    {
        $value = $this->integer($request, $field);
        if ($value <= 0) {
            throw new InvalidArgumentException("{$field} must be a positive integer.");
        }

        return $value;
    }

    private function positiveQueryInteger(Request $request, string $field, ?int $default = null): int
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

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function adminListItem(array $row): array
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

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function adminDetailItem(array $row): array
    {
        $item = $this->adminListItem($row);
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

    private function utcDateTime(mixed $value): string
    {
        $formatted = $this->nullableUtcDateTime($value);
        if ($formatted === null) {
            throw new RuntimeException('Required UTC datetime is missing.');
        }
        return $formatted;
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

    private function integer(Request $request, string $field): int
    {
        $value = $request->getPost($field);
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/\A-?(?:0|[1-9][0-9]*)\z/', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be an integer.");
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new InvalidArgumentException("{$field} is outside the supported integer range.");
        }
        return $parsed;
    }

    private function string(Request $request, string $field): string
    {
        $value = $request->getPost($field);
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string.");
        }
        return $value;
    }

    private function dateTime(Request $request, string $field): DateTimeImmutable
    {
        $value = $this->string($request, $field);
        $parts = [];
        if (preg_match(self::RFC3339_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }

        [$year, $month, $day] = array_map('intval', explode('-', $parts['date']));
        [$hour, $minute, $second] = array_map('intval', explode(':', $parts['time']));
        $offsetHour = $parts['offset'] === 'Z' ? 0 : (int) substr($parts['offset'], 1, 2);
        $offsetMinute = $parts['offset'] === 'Z' ? 0 : (int) substr($parts['offset'], 4, 2);
        if (
            !checkdate($month, $day, $year)
            || $hour > 23
            || $minute > 59
            || $second > 59
            || $offsetHour > 23
            || $offsetMinute > 59
        ) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }

        $fraction = $parts['fraction'] ?? '';
        $offset = $parts['offset'] === 'Z' ? '+00:00' : $parts['offset'];
        $format = self::RFC3339_BASE_FORMAT . ($fraction === '' ? '' : '.u') . 'P';
        $normalized = $parts['date'] . 'T' . $parts['time']
            . ($fraction === '' ? '' : '.' . str_pad($fraction, 6, '0'))
            . $offset;
        $dateTime = DateTimeImmutable::createFromFormat('!' . $format, $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $dateTime === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $dateTime->format($format) !== $normalized
        ) {
            throw new InvalidArgumentException("{$field} must be an RFC 3339 timestamp with an offset.");
        }
        return $dateTime;
    }

    /** Trả token dạng DATETIME(6) `Y-m-d H:i:s.uuuuuu` cho service. */
    private function updatedAtToken(Request $request, string $field): string
    {
        $value = $this->string($request, $field);
        $parts = [];
        if (preg_match(self::UPDATED_AT_TOKEN_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$field} must be the updated_at value returned by detail.");
        }

        $token = $parts['date'] . ' ' . $parts['time'];
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $token, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i:s.u') !== $token
        ) {
            throw new InvalidArgumentException("{$field} must be the updated_at value returned by detail.");
        }
        return $token;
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
