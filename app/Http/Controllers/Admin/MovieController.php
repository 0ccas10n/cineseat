<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Support\ExceptionSummary;
use App\Http\Requests\Admin\MovieArchiveRequest;
use App\Http\Requests\Admin\MovieCreateRequest;
use App\Http\Requests\Admin\MovieDetailRequest;
use App\Http\Requests\Admin\MovieRestoreRequest;
use App\Http\Requests\Admin\MovieUpdateRequest;
use App\Http\Requests\Admin\PaginationRequest;
use App\Http\Responses\AdminResponses;
use App\Services\AdminMovieService;
use App\Services\MovieException;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * JSON quản trị phim. Quyền và CSRF do AdminGate kiểm; input do FormRequest parse; service sở hữu
 * transaction. Mã lỗi công khai cố định, log chỉ ghi tóm tắt đã che.
 */
final class MovieController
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
            $rows = $this->service()->findAdminPage($perPage + 1, ($page - 1) * $perPage);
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

    public function detail(MovieDetailRequest $request): Response
    {
        try {
            $row = $this->service()->findAdminById($request->movieId());
            if ($row === null) {
                return AdminResponses::jsonError(404, 'movie_not_found');
            }
            $movie = $this->detailItem($row);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (Throwable $e) {
            return $this->unexpected('detail', $e);
        }

        return AdminResponses::json(200, ['ok' => true, 'movie' => $movie]);
    }

    public function create(MovieCreateRequest $request): Response
    {
        try {
            $result = $this->service()->create($request->fields());
            $updatedAt = $this->utcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (MovieException $e) {
            return $this->serviceError('create', $e, null);
        } catch (Throwable $e) {
            return $this->unexpected('create', $e);
        }

        return AdminResponses::json(201, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'movie_id' => $result['movieId'],
            'slug' => $result['slug'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function update(MovieUpdateRequest $request): Response
    {
        $movieId = $request->movieId();
        try {
            $result = $this->service()->update($movieId, $request->token(), $request->fields());
            // null chỉ khi `unchanged` trên dòng legacy: cùng biểu diễn với detail.
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (MovieException $e) {
            return $this->serviceError('update', $e, $movieId);
        } catch (Throwable $e) {
            return $this->unexpected('update', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'movie_id' => $result['movieId'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function archive(MovieArchiveRequest $request): Response
    {
        $movieId = $request->movieId();
        try {
            $result = $this->service()->archive($movieId, $request->token());
            // null chỉ khi `already_archived` trên dòng legacy: cùng biểu diễn với detail.
            $updatedAt = $this->nullableUtcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (MovieException $e) {
            return $this->serviceError('archive', $e, $movieId);
        } catch (Throwable $e) {
            return $this->unexpected('archive', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'movie_id' => $result['movieId'],
            'status' => 'archived',
            'updated_at' => $updatedAt,
        ]);
    }

    public function restore(MovieRestoreRequest $request): Response
    {
        $movieId = $request->movieId();
        try {
            $result = $this->service()->restore($movieId, $request->token());
            $updatedAt = $this->utcDateTime($result['updatedAt']);
        } catch (InvalidArgumentException) {
            return AdminResponses::jsonError(400, 'invalid_request');
        } catch (MovieException $e) {
            return $this->serviceError('restore', $e, $movieId);
        } catch (Throwable $e) {
            return $this->unexpected('restore', $e);
        }

        return AdminResponses::json(200, [
            'ok' => true,
            'outcome' => $result['outcome'],
            'movie_id' => $result['movieId'],
            'status' => 'draft',
            'updated_at' => $updatedAt,
        ]);
    }

    private function service(): AdminMovieService
    {
        return new AdminMovieService($this->connection);
    }

    private function serviceError(string $action, MovieException $e, ?int $movieId): Response
    {
        $context = $e->context();

        return match ($e->reason()) {
            MovieException::INVALID_INPUT => AdminResponses::json(422, [
                'ok' => false,
                'error' => 'invalid_movie',
                'field' => (string) ($context['field'] ?? ''),
            ]),
            MovieException::NOT_FOUND => AdminResponses::jsonError(404, 'movie_not_found'),
            MovieException::STALE => AdminResponses::jsonError(409, 'stale_movie'),
            MovieException::ARCHIVED => AdminResponses::jsonError(409, 'movie_archived'),
            MovieException::NOT_ARCHIVED => AdminResponses::jsonError(409, 'movie_not_archived'),
            MovieException::HAS_ACTIVE_SHOWTIMES => AdminResponses::json(409, [
                'ok' => false,
                'error' => 'movie_has_active_showtimes',
                'draft_showtimes' => (int) ($context['draft_showtimes'] ?? 0),
                'open_showtimes' => (int) ($context['open_showtimes'] ?? 0),
            ]),
            MovieException::SLUG_CONFLICT => AdminResponses::jsonError(409, 'slug_conflict'),
            MovieException::INCONSISTENT_STATE => AdminResponses::jsonError(409, 'inconsistent_movie_state'),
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

        return AdminResponses::json(503, $payload);
    }

    private function serviceUnavailable(string $action, MovieException $e): Response
    {
        error_log("[admin.movies.{$action}] service unavailable: " . ExceptionSummary::of($e));

        return AdminResponses::jsonError(503, 'service_unavailable');
    }

    private function unexpected(string $action, Throwable $e): Response
    {
        $kind = $e instanceof PDOException ? 'persistence failure' : 'unexpected failure';
        error_log("[admin.movies.{$action}] {$kind}: " . ExceptionSummary::of($e));

        return AdminResponses::jsonError(503, 'service_unavailable');
    }

    /**
     * Whitelist field của detail; ép kiểu vì PDO có thể trả cột số dưới dạng chuỗi.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function detailItem(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'title_en' => $this->nullableString($row['title_en']),
            'original_title' => $this->nullableString($row['original_title']),
            'overview' => $this->nullableString($row['overview']),
            'overview_en' => $this->nullableString($row['overview_en']),
            'duration_minutes' => (int) $row['duration_minutes'],
            'release_date' => $this->nullableDate($row['release_date']),
            'age_rating' => $this->nullableString($row['age_rating']),
            'poster_path' => $this->nullableString($row['poster_path']),
            'poster_path_en' => $this->nullableString($row['poster_path_en']),
            'status' => (string) $row['status'],
            'created_at' => $this->nullableUtcDateTime($row['created_at']),
            'updated_at' => $this->nullableUtcDateTime($row['updated_at']),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function listItem(array $row): array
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
}
