<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Database\OwnedTransaction;
use App\Services\Admin\AdminWriteException;
use App\Services\Admin\OwnsAdminTransaction;
use App\Services\AdminMovieService;
use App\Services\Tmdb\TmdbException;
use App\Services\Tmdb\TmdbMovieReader;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Nhập và đồng bộ lại phim từ TMDB sau khi admin xem trước (M6 D3–D6).
 *
 * TMDB luôn được gọi ngoài transaction. Bước xác nhận chỉ nhận dấu vân tay của bản đã xem, không nhận dữ liệu phim
 * từ trình duyệt. Phim mới là `draft`; đồng bộ lại không đổi `status`, `slug` và không đụng suất, giá, đơn. Giá trị
 * TMDB trống không xóa dữ liệu đang có.
 */
final class CatalogImportService
{
    use OwnsAdminTransaction;

    /** Cột nội dung lấy từ TMDB; tên khóa của `TmdbMovieReader` trùng tên cột. */
    private const CONTENT_COLUMNS = [
        'title', 'title_en', 'original_title', 'overview', 'overview_en', 'duration_minutes', 'release_date',
        'age_rating', 'poster_path', 'poster_path_en', 'backdrop_path', 'trailer_key',
    ];
    private const MOVIE_COLUMNS = ['id', 'status', 'updated_at', 'metadata_synced_at', ...self::CONTENT_COLUMNS];
    private const MAX_SLUG_ATTEMPTS = 5;
    /** Token mới luôn lớn hơn token cũ kể cả khi đồng hồ DB lùi; NULL cũ thì lấy giờ DB. Cùng công thức sửa phim. */
    private const NEXT_UPDATED_AT = 'COALESCE(GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND), UTC_TIMESTAMP(6))';

    public function __construct(private readonly Connection $connection, private readonly TmdbMovieReader $reader)
    {
    }

    /**
     * @return array{tmdb:array<string,mixed>,existing:?array<string,mixed>,same_title_movie_id:?int} `existing` là
     *         phim đã nhập (giá trị hiện tại cùng tên khóa với `tmdb`); `same_title_movie_id` là phim nhập tay trùng
     *         tên, chỉ báo khi chưa nhập
     * @throws AdminWriteException|TmdbException
     */
    public function preview(int $tmdbId): array
    {
        $tmdb = $this->read($tmdbId);

        return ['tmdb' => $tmdb] + OwnedTransaction::read(function () use ($tmdbId, $tmdb): array {
            $row = $this->connection->table('movies')->where('tmdb_id', $tmdbId)->first(self::MOVIE_COLUMNS);
            if ($row === null) {
                return ['existing' => null, 'same_title_movie_id' => $this->sameTitle($tmdb)];
            }
            $existing = (array) $row;
            $existing['movie_id'] = (int) $row->id;
            $existing['duration_minutes'] = (int) $row->duration_minutes;
            $existing['genres'] = $this->linkedGenres((int) $row->id);
            unset($existing['id']);

            return ['existing' => $existing, 'same_title_movie_id' => null];
        });
    }

    /**
     * @param ?int $movieId phim đã thấy trong bản xem trước; null = nhập mới
     * @param ?string $expectedUpdatedAt `updated_at` đã thấy (`Y-m-d H:i:s.uuuuuu`), null nếu dòng chưa có
     * @param ?int $durationMinutes chỉ dùng khi TMDB không có thời lượng
     * @return array{outcome:'created'|'updated'|'unchanged',movie_id:int}
     * @throws AdminWriteException|TmdbException
     */
    public function import(
        int $tmdbId,
        string $fingerprint,
        ?int $movieId,
        ?string $expectedUpdatedAt,
        ?int $durationMinutes
    ): array {
        if ($durationMinutes !== null
            && ($durationMinutes < 1 || $durationMinutes > TmdbMovieReader::MAX_DURATION_MINUTES)) {
            throw AdminWriteException::of(AdminWriteException::INVALID_DURATION);
        }
        $tmdb = $this->read($tmdbId);
        if (!hash_equals($tmdb['fingerprint'], $fingerprint)) {
            throw AdminWriteException::of(AdminWriteException::PREVIEW_CHANGED);
        }
        $tmdb['duration_minutes'] ??= $durationMinutes;

        $outcome = 'created';
        $id = $this->write(function () use ($tmdb, $movieId, $expectedUpdatedAt, &$outcome): int {
            if ($movieId === null) {
                return $this->create($tmdb);
            }
            $outcome = $this->refresh($tmdb, $movieId, $expectedUpdatedAt) ? 'updated' : 'unchanged';

            return $movieId;
        });

        return ['outcome' => $outcome, 'movie_id' => $id];
    }

    /** Phim có `tmdb_id`, đồng bộ cũ nhất trước (chưa từng đồng bộ đứng đầu). @return array{items:list<array<string,mixed>>,has_more:bool} */
    public function imported(int $page, int $perPage): array
    {
        $rows = OwnedTransaction::read(fn (): array => $this->connection->table('movies')->whereNotNull('tmdb_id')
            ->orderBy('metadata_synced_at')->orderBy('id')
            ->offset(($page - 1) * $perPage)->limit($perPage + 1)
            ->get(['id as movie_id', 'tmdb_id', 'title', 'status', 'metadata_synced_at'])
            ->map(static fn (object $row): array => (array) $row)->all());

        return ['items' => array_slice($rows, 0, $perPage), 'has_more' => count($rows) > $perPage];
    }

    /**
     * @param list<int> $tmdbIds
     * @return array<int,int> `tmdb_id => movie_id` của phim đã nhập
     */
    public function importedIds(array $tmdbIds): array
    {
        if ($tmdbIds === []) {
            return [];
        }

        return OwnedTransaction::read(fn (): array => $this->connection->table('movies')
            ->whereIn('tmdb_id', $tmdbIds)->pluck('id', 'tmdb_id')
            ->map(static fn (mixed $id): int => (int) $id)->all());
    }

    /** @return array<string,mixed> */
    private function read(int $tmdbId): array
    {
        $tmdb = $this->reader->read($tmdbId);
        if ($tmdb['adult']) {
            throw AdminWriteException::of(AdminWriteException::ADULT_MOVIE);
        }

        return $tmdb;
    }

    /** @param array<string,mixed> $tmdb */
    private function create(array $tmdb): int
    {
        if ($this->connection->table('movies')->where('tmdb_id', $tmdb['tmdb_id'])->lockForUpdate()->first('id') !== null) {
            throw AdminWriteException::of(AdminWriteException::ALREADY_IMPORTED);
        }
        if ($tmdb['duration_minutes'] === null) {
            throw AdminWriteException::of(AdminWriteException::DURATION_REQUIRED);
        }
        $now = $this->connection->raw('UTC_TIMESTAMP(6)');
        $row = array_intersect_key($tmdb, array_flip(self::CONTENT_COLUMNS)) + [
            'tmdb_id' => $tmdb['tmdb_id'], 'status' => 'draft', 'metadata_locale' => $tmdb['metadata_locale'],
            'metadata_synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ];
        $base = AdminMovieService::slugBase($tmdb['title']);
        for ($attempt = 1; ; $attempt++) {
            $slug = $attempt === 1 ? $base : $base . '-' . bin2hex(random_bytes(3));
            try {
                $id = (int) $this->connection->table('movies')->insertGetId($row + ['slug' => $slug]);
                break;
            } catch (UniqueConstraintViolationException $e) {
                // Hai UQ có thể trùng: `tmdb_id` do người khác vừa nhập, còn slug thì thử hậu tố khác.
                if (str_contains((string) $e->getPrevious()?->getMessage(), 'uq_movies_tmdb_id')) {
                    throw AdminWriteException::of(AdminWriteException::ALREADY_IMPORTED);
                }
                if ($attempt >= self::MAX_SLUG_ATTEMPTS) {
                    throw $e;
                }
            }
        }
        $this->syncGenres($id, $tmdb['genres']);

        return $id;
    }

    /**
     * @param array<string,mixed> $tmdb
     * @return bool có nội dung hay thể loại nào đổi
     */
    private function refresh(array $tmdb, int $movieId, ?string $expectedUpdatedAt): bool
    {
        $row = $this->connection->table('movies')->where('tmdb_id', $tmdb['tmdb_id'])->lockForUpdate()
            ->first(self::MOVIE_COLUMNS);
        if ($row === null || (int) $row->id !== $movieId || $row->updated_at !== $expectedUpdatedAt) {
            throw AdminWriteException::of(AdminWriteException::STALE);
        }
        if ($row->status === 'archived') {
            throw AdminWriteException::of(AdminWriteException::MOVIE_ARCHIVED);
        }
        $changes = [];
        $kept = [];
        foreach (self::CONTENT_COLUMNS as $column) {
            $current = $column === 'duration_minutes' ? (int) $row->{$column} : $row->{$column};
            // Giá trị bù từ bản tiếng Anh chỉ lấp cột còn trống; bản Việt đang có được giữ.
            if (in_array($column, $tmdb['fallback_fields'], true) && $current !== null && trim((string) $current) !== '') {
                $kept[] = $column;
                continue;
            }
            if ($tmdb[$column] !== null && $tmdb[$column] !== $current) {
                $changes[$column] = $tmdb[$column];
            }
        }
        // `metadata_locale` là ngôn ngữ của `overview`: giữ mô tả cũ thì giữ luôn ngôn ngữ của nó.
        $locale = in_array('overview', $kept, true) ? [] : ['metadata_locale' => $tmdb['metadata_locale']];
        $this->connection->table('movies')->where('id', $movieId)->update($changes + $locale + [
            'metadata_synced_at' => $this->connection->raw('UTC_TIMESTAMP(6)'),
            'updated_at' => $this->connection->raw(self::NEXT_UPDATED_AT),
        ]);
        $genresChanged = $this->syncGenres($movieId, $tmdb['genres']);

        return $changes !== [] || $genresChanged;
    }

    /**
     * Thể loại ghi theo `tmdb_id` tăng dần để hai lần nhập không khóa chéo. Chỉ thay liên kết của thể loại có
     * `tmdb_id`; thể loại tạo tay giữ nguyên. TMDB không trả thể loại nào thì giữ liên kết đang có.
     *
     * @param list<array{tmdb_id:int,name:string,name_en:?string}> $genres
     * @return bool danh sách thể loại TMDB của phim (kể cả tên) có đổi
     */
    private function syncGenres(int $movieId, array $genres): bool
    {
        if ($genres === []) {
            return false;
        }
        $before = $this->linkedGenres($movieId);
        $now = $this->connection->raw('UTC_TIMESTAMP(6)');
        $wanted = [];
        foreach ($genres as $genre) {
            $this->connection->table('genres')->upsert(
                [$genre + ['created_at' => $now, 'updated_at' => $now]],
                ['tmdb_id'],
                // Như cột phim: TMDB thiếu tên tiếng Anh thì giữ tên đang có.
                ['name', 'updated_at', 'name_en' => $this->connection->raw('COALESCE(VALUES(`name_en`), `name_en`)')]
            );
            $wanted[] = (int) $this->connection->table('genres')->where('tmdb_id', $genre['tmdb_id'])->value('id');
        }
        $current = $this->connection->table('movie_genres as mg')->join('genres as g', 'g.id', '=', 'mg.genre_id')
            ->where('mg.movie_id', $movieId)->whereNotNull('g.tmdb_id')->pluck('mg.genre_id')
            ->map(static fn (mixed $id): int => (int) $id)->all();
        $removed = array_values(array_diff($current, $wanted));
        if ($removed !== []) {
            $this->connection->table('movie_genres')->where('movie_id', $movieId)->whereIn('genre_id', $removed)->delete();
        }
        foreach (array_diff($wanted, $current) as $genreId) {
            $this->connection->table('movie_genres')
                ->insert(['movie_id' => $movieId, 'genre_id' => $genreId, 'created_at' => $now]);
        }

        return $before !== $this->linkedGenres($movieId);
    }

    /** @return list<array{tmdb_id:int,name:string,name_en:?string}> thể loại TMDB đang gắn với phim */
    private function linkedGenres(int $movieId): array
    {
        return $this->connection->table('movie_genres as mg')->join('genres as g', 'g.id', '=', 'mg.genre_id')
            ->where('mg.movie_id', $movieId)->whereNotNull('g.tmdb_id')->orderBy('g.tmdb_id')
            ->get(['g.tmdb_id', 'g.name', 'g.name_en'])
            ->map(static fn (object $row): array => ['tmdb_id' => (int) $row->tmdb_id, 'name' => (string) $row->name,
                'name_en' => $row->name_en === null ? null : (string) $row->name_en])
            ->all();
    }

    /** @param array<string,mixed> $tmdb */
    private function sameTitle(array $tmdb): ?int
    {
        $titles = array_values(array_filter([$tmdb['title'], $tmdb['original_title']]));
        $id = $this->connection->table('movies')->whereNull('tmdb_id')
            ->where(static function ($query) use ($titles): void {
                $query->whereIn('title', $titles)->orWhereIn('original_title', $titles);
            })->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }
}
