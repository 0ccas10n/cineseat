<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Legacy\Models\Movie;
use App\Services\AdminMovieService;
use App\Services\MovieException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * API quản trị phim (Task 5.2): danh sách, chi tiết, tạo, sửa, lưu trữ.
 *
 * Quyền admin (và CSRF cho POST) đã được guard `/api/admin/` kiểm trước handler.
 * Controller chỉ kiểm hình dạng request (sai ⇒ 400) rồi chuyển chuỗi cho
 * AdminMovieService; nghiệp vụ (422/404/409) và transaction nằm ở service.
 * Các helper phân trang/thời gian/JSON chép từ AdminShowtimeController để giữ cùng
 * hợp đồng mà không chạm controller đã nghiệm thu.
 */
final class AdminMovieController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    /** Token đồng thời đúng dạng `updated_at` mà detail trả về: UTC, đủ 6 chữ số microsecond. */
    private const UPDATED_AT_TOKEN_PATTERN = '/\A(?<date>[0-9]{4}-[0-9]{2}-[0-9]{2})'
        . 'T(?<time>[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6})Z\z/D';

    /** Trường không sửa được qua form: gửi kèm là lỗi request, không bỏ qua câm. */
    private const PROTECTED_FIELDS = [
        'id', 'slug', 'tmdb_id', 'backdrop_path', 'trailer_key',
        'metadata_locale', 'metadata_synced_at', 'created_at', 'updated_at',
    ];

    public function __construct(
        private readonly Movie $movies,
        private readonly AdminMovieService $service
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

            $rows = $this->movies->findAdminPage($perPage + 1, ($page - 1) * $perPage);
            $hasMore = count($rows) > $perPage;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = array_map(fn(array $row): array => $this->adminListItem($row), $rows);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (PDOException $e) {
            error_log('[admin.movies.index] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.movies.index] unexpected failure: ' . ExceptionSummary::of($e));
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
            $movieId = $this->positiveQueryInteger($request, 'movie_id', null);
            $row = $this->movies->findAdminById($movieId);
            if ($row === null) {
                return $this->jsonError(404, 'movie_not_found');
            }
            $movie = $this->adminDetailItem($row);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (PDOException $e) {
            error_log('[admin.movies.detail] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.movies.detail] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, ['ok' => true, 'movie' => $movie]);
    }

    public function create(Request $request): Response
    {
        try {
            $this->rejectProtectedFields($request);
            $result = $this->service->create($this->formFields($request));
            $updatedAt = $this->utcToken($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (MovieException $e) {
            return $this->serviceError('create', $e, null);
        } catch (PDOException $e) {
            error_log('[admin.movies.create] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.movies.create] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(201, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'movie_id' => $result['movieId'],
            'slug' => $result['slug'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function update(Request $request): Response
    {
        $movieId = null;
        try {
            $this->rejectProtectedFields($request);
            $movieId = $this->positivePostInteger($request, 'movie_id');
            $result = $this->service->update(
                $movieId,
                $this->expectedUpdatedAt($request),
                $this->formFields($request)
            );
            // null chỉ khi `unchanged` trên dòng legacy: cùng biểu diễn với detail.
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (MovieException $e) {
            return $this->serviceError('update', $e, $movieId);
        } catch (PDOException $e) {
            error_log('[admin.movies.update] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.movies.update] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'movie_id' => $result['movieId'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function archive(Request $request): Response
    {
        $movieId = null;
        try {
            $this->rejectProtectedFields($request);
            $movieId = $this->positivePostInteger($request, 'movie_id');
            $result = $this->service->archive($movieId, $this->expectedUpdatedAt($request));
            // null chỉ khi `already_archived` trên dòng legacy: cùng biểu diễn với detail.
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return $this->jsonError(400, 'invalid_request');
        } catch (MovieException $e) {
            return $this->serviceError('archive', $e, $movieId);
        } catch (PDOException $e) {
            error_log('[admin.movies.archive] persistence failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.movies.archive] unexpected failure: ' . ExceptionSummary::of($e));
            return $this->jsonError(503, 'service_unavailable');
        }

        return $this->json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'movie_id' => $result['movieId'],
            'status' => 'archived',
            'updated_at' => $updatedAt,
        ]);
    }

    private function serviceError(string $action, MovieException $e, ?int $movieId): Response
    {
        $context = $e->context();

        return match ($e->reason()) {
            MovieException::INVALID_INPUT => $this->json(422, [
                'ok' => false,
                'error' => 'invalid_movie',
                'field' => (string) ($context['field'] ?? ''),
            ]),
            MovieException::NOT_FOUND => $this->jsonError(404, 'movie_not_found'),
            MovieException::STALE => $this->jsonError(409, 'stale_movie'),
            MovieException::ARCHIVED => $this->jsonError(409, 'movie_archived'),
            MovieException::HAS_ACTIVE_SHOWTIMES => $this->json(409, [
                'ok' => false,
                'error' => 'movie_has_active_showtimes',
                'draft_showtimes' => (int) ($context['draft_showtimes'] ?? 0),
                'open_showtimes' => (int) ($context['open_showtimes'] ?? 0),
            ]),
            MovieException::SLUG_CONFLICT => $this->jsonError(409, 'slug_conflict'),
            MovieException::INCONSISTENT_STATE => $this->jsonError(409, 'inconsistent_movie_state'),
            MovieException::COMMIT_OUTCOME_UNKNOWN => $this->commitOutcomeUnknown($action, $e, $movieId),
            // CALLER_TRANSACTION, TRANSACTION_BEGIN_FAILED, TRANSACTION_CLOSE_FAILED, ROLLBACK_FAILED và lý do lạ.
            default => $this->serviceUnavailable($action, $e),
        };
    }

    /** Chưa biết đã ghi hay chưa: trả id ứng viên (nếu có) để đối chiếu, không tự retry. */
    private function commitOutcomeUnknown(string $action, MovieException $e, ?int $movieId): Response
    {
        error_log("[admin.movies.{$action}] commit outcome unknown: " . ExceptionSummary::of($e));
        $payload = ['ok' => false, 'error' => 'commit_outcome_unknown'];
        $candidateId = $movieId ?? ($e->context()['movie_id'] ?? null);
        if (is_int($candidateId) && $candidateId > 0) {
            $payload['movie_id'] = $candidateId;
        }

        return $this->json(503, $payload);
    }

    private function serviceUnavailable(string $action, MovieException $e): Response
    {
        error_log("[admin.movies.{$action}] service unavailable: " . ExceptionSummary::of($e));
        return $this->jsonError(503, 'service_unavailable');
    }

    private function rejectProtectedFields(Request $request): void
    {
        foreach (self::PROTECTED_FIELDS as $field) {
            if (array_key_exists($field, $request->getPostParams())) {
                throw new InvalidArgumentException("{$field} không sửa được qua API này.");
            }
        }
    }

    /**
     * Tám trường form phải có mặt và là chuỗi (rỗng được); nội dung do service kiểm.
     *
     * @return array<string,string>
     */
    private function formFields(Request $request): array
    {
        $fields = [];
        foreach (AdminMovieService::FORM_FIELDS as $field) {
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
    private function adminDetailItem(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'original_title' => $this->nullableString($row['original_title']),
            'overview' => $this->nullableString($row['overview']),
            'duration_minutes' => (int) $row['duration_minutes'],
            'release_date' => $this->nullableDate($row['release_date']),
            'age_rating' => $this->nullableString($row['age_rating']),
            'poster_path' => $this->nullableString($row['poster_path']),
            'status' => (string) $row['status'],
            'created_at' => $this->nullableUtcDateTime($row['created_at']),
            'updated_at' => $this->nullableUtcDateTime($row['updated_at']),
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function adminListItem(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'original_title' => $this->nullableString($row['original_title']),
            'duration_minutes' => (int) $row['duration_minutes'],
            'release_date' => $this->nullableDate($row['release_date']),
            'age_rating' => $this->nullableString($row['age_rating']),
            'status' => (string) $row['status'],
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

    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /** Cột DATE: giữ đúng `YYYY-MM-DD`, không đổi múi giờ. */
    private function nullableDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
            throw new RuntimeException('Date has an unexpected format.');
        }
        return $value;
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
