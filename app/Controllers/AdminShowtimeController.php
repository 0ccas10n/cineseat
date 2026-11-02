<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Models\Showtime;
use App\Services\CancelShowtimeException;
use App\Services\CreateShowtimeException;
use App\Services\Pricing\IndeterminatePriceException;
use App\Services\PublishException;
use App\Services\ShowtimeCanceller;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Chuyển request quản trị thành lời gọi tạo/publish/cancel suất; nghiệp vụ nằm ở service.
 */
final class AdminShowtimeController
{
    private const RFC3339_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2})'
        . '(?:\.(?<fraction>[0-9]{1,6}))?'
        . '(?<offset>Z|[+-][0-9]{2}:[0-9]{2})\z/D';
    private const RFC3339_BASE_FORMAT = 'Y-m-d\TH:i:s';

    public function __construct(
        private readonly ShowtimeCreator $creator,
        private readonly ShowtimePublisher $publisher,
        private readonly Showtime $showtimes,
        private readonly ShowtimeCanceller $canceller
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
            error_log('[admin.showtimes.index] persistence failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.index] unexpected failure: ' . $e->getMessage());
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
            error_log('[admin.showtimes.detail] persistence failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.detail] unexpected failure: ' . $e->getMessage());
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
            error_log('[admin.showtimes.create] persistence failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.create] unexpected failure: ' . $e->getMessage());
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
            error_log('[admin.showtimes.publish] persistence failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.publish] unexpected failure: ' . $e->getMessage());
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
            error_log('[admin.showtimes.cancel] persistence failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.showtimes.cancel] unexpected failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'showtime_id' => $result['showtimeId'],
            'status' => 'cancelled',
        ]);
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
        error_log('[admin.showtimes.create] commit outcome unknown: ' . $e->getMessage());
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        $candidateId = $e->context()['showtime_id'] ?? null;
        if (is_int($candidateId) && $candidateId > 0) {
            $payload['showtime_id'] = $candidateId;
        }

        return $this->json(503, $payload);
    }

    private function creatorUnavailable(CreateShowtimeException $e): Response
    {
        error_log('[admin.showtimes.create] creator unavailable: ' . $e->getMessage());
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
        error_log('[admin.showtimes.publish] commit outcome unknown: ' . $e->getMessage());
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        $showtimeId = $e->context()['showtime_id'] ?? null;
        if (is_int($showtimeId) && $showtimeId > 0) {
            $payload['showtime_id'] = $showtimeId;
        }

        return $this->json(503, $payload);
    }

    private function publisherUnavailable(PublishException $e): Response
    {
        error_log('[admin.showtimes.publish] publisher unavailable: ' . $e->getMessage());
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
        error_log('[admin.showtimes.cancel] commit outcome unknown: ' . $e->getMessage());

        return $this->json(503, [
            'ok' => false,
            'error' => 'commit_outcome_unknown',
            'showtime_id' => $showtimeId,
        ]);
    }

    private function cancellerUnavailable(CancelShowtimeException $e): Response
    {
        error_log('[admin.showtimes.cancel] canceller unavailable: ' . $e->getMessage());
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
