<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\PaginationRequest;
use App\Http\Requests\Admin\TmdbImportRequest;
use App\Http\Requests\Admin\TmdbPreviewRequest;
use App\Http\Requests\Admin\TmdbSearchRequest;
use App\Services\Catalog\CatalogImportService;
use App\Services\Tmdb\TmdbMovieReader;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;

/** JSON của trang "Nhập từ TMDB": tìm, xem trước, xác nhận nhập hoặc đồng bộ lại, danh sách đã nhập. */
final class TmdbController
{
    use FormatsAdminValues;
    use RespondsToAdminAction;

    /** Điều khoản API TMDB cấm giữ dữ liệu quá 6 tháng: nhắc đồng bộ lại sớm hơn một tháng (M6 D6). */
    private const STALE_AFTER = '-150 days';

    public function __construct(private readonly Connection $connection, private readonly TmdbMovieReader $reader)
    {
    }

    public function search(TmdbSearchRequest $request): Response
    {
        return $this->run('tmdb.search', function () use ($request): array {
            $result = $this->reader->search($request->searchText(), $request->page());
            $imported = $this->service()->importedIds(array_column($result['items'], 'tmdb_id'));

            return [200, [
                'items' => array_map(static fn (array $item): array => $item
                    + ['movie_id' => $imported[$item['tmdb_id']] ?? null], $result['items']),
                'pagination' => ['page' => $request->page(), 'total_pages' => $result['total_pages']],
            ]];
        });
    }

    public function preview(TmdbPreviewRequest $request): Response
    {
        return $this->run('tmdb.preview', function () use ($request): array {
            $preview = $this->service()->preview($request->tmdbId());
            unset($preview['tmdb']['adult']);
            if ($preview['existing'] !== null) {
                foreach (['updated_at', 'metadata_synced_at'] as $column) {
                    $preview['existing'][$column] = $this->nullableUtcDateTime($preview['existing'][$column]);
                }
            }

            return [200, $preview];
        });
    }

    public function imported(PaginationRequest $request): Response
    {
        return $this->run('tmdb.imported', function () use ($request): array {
            $result = $this->service()->imported($request->page(), $request->perPage());
            // Hai chuỗi cùng dạng UTC nên so chuỗi được.
            $limit = (new DateTimeImmutable(self::STALE_AFTER, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');

            return [200, [
                'items' => array_map(function (array $row) use ($limit): array {
                    $synced = $this->nullableUtcDateTime($row['metadata_synced_at']);

                    return [
                        'movie_id' => (int) $row['movie_id'],
                        'tmdb_id' => (int) $row['tmdb_id'],
                        'title' => (string) $row['title'],
                        'status' => (string) $row['status'],
                        'metadata_synced_at' => $synced,
                        'stale' => $synced === null || $synced < $limit,
                    ];
                }, $result['items']),
                'pagination' => [
                    'page' => $request->page(), 'per_page' => $request->perPage(), 'has_more' => $result['has_more'],
                ],
            ]];
        });
    }

    public function import(TmdbImportRequest $request): Response
    {
        return $this->run('tmdb.import', function () use ($request): array {
            $result = $this->service()->import($request->tmdbId(), $request->fingerprint(), $request->movieId(),
                $request->expectedToken(), $request->durationMinutes());

            return [$result['outcome'] === 'created' ? 201 : 200, $result];
        });
    }

    private function service(): CatalogImportService
    {
        return new CatalogImportService($this->connection, $this->reader);
    }
}
