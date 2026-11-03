<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Models\Movie;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * API quản trị danh sách phim (Task 5.2, chỉ đọc).
 *
 * Quyền admin đã được guard `/api/admin/` kiểm trước handler; GET không cần CSRF.
 * Các helper phân trang/thời gian/JSON chép từ AdminShowtimeController để giữ cùng
 * hợp đồng mà không chạm controller đã nghiệm thu.
 */
final class AdminMovieController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    public function __construct(private readonly Movie $movies)
    {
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
            error_log('[admin.movies.index] persistence failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[admin.movies.index] unexpected failure: ' . $e->getMessage());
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

    private function positiveQueryInteger(Request $request, string $field, int $default): int
    {
        $value = $request->getQuery($field);
        if ($value === null) {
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
