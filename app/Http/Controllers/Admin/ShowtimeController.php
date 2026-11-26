<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Database;
use App\Core\ExceptionSummary;
use App\Http\Requests\Admin\PaginationRequest;
use App\Http\Requests\Admin\ShowtimeDetailRequest;
use App\Http\Responses\AdminResponses;
use App\Legacy\Models\Showtime;
use Illuminate\Http\Response;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * JSON quản trị suất chiếu. Quyền và CSRF do AdminGate kiểm; input do FormRequest parse; nghiệp vụ
 * nằm ở service. Mã lỗi công khai cố định, log chỉ ghi tóm tắt đã che.
 * shortcut: còn dùng model PDO trên `Database`, viết lại ở Task 9 của P6.
 */
final class ShowtimeController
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
            $rows = (new Showtime($this->database))->findAdminPage($perPage + 1, ($page - 1) * $perPage);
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

    public function detail(ShowtimeDetailRequest $request): Response
    {
        try {
            $row = (new Showtime($this->database))->findAdminById($request->showtimeId());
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
