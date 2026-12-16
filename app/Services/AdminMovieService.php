<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * AdminMovieService — tạo, sửa và lưu trữ (xóa mềm) phim từ form quản trị (Task 5.2).
 *
 * Form chỉ ghi mười một trường: title, title_en, original_title, overview, overview_en, duration_minutes,
 * release_date, age_rating, poster_path, poster_path_en, status (`draft`/`published`). Slug sinh
 * một lần lúc tạo và không bao giờ sửa; cột ngoài form (tmdb_id, metadata_*,
 * backdrop_path, trailer_key) không nằm trong câu ghi nên giữ nguyên.
 * `archived` chỉ ghi qua `archive()`; `restore()` đưa phim đã lưu trữ về `draft`.
 *
 * Protocol khóa (READ COMMITTED, service sở hữu transaction):
 * - Update/archive khóa dòng phim `FOR UPDATE` rồi mới kiểm token/trạng thái.
 * - Archive chỉ khóa dòng phim, rồi đếm suất `draft`/`open` bằng statement mới sau
 *   khóa. ShowtimeCreator khóa phim `FOR SHARE` (room → movie) trước khi INSERT,
 *   Publisher khóa `FOR UPDATE` (room → showtime → cinema → movie) và Updater chỉ
 *   sửa suất draft đã có (draft tồn tại thì archive đã bị chặn), nên archive không
 *   thể commit cùng lúc với việc tạo/mở bán suất cho phim đó. Bảo đảm này chỉ áp
 *   dụng cho writer đi qua các service trên; SQL ghi thẳng ngoài ứng dụng không bị chặn.
 * - Archive giữ đúng một khóa nên không tạo vòng chờ với thứ tự room → … → movie.
 *
 * Optimistic concurrency: caller gửi lại `updated_at` đã đọc (DATETIME(6) UTC, hoặc
 * null nếu dòng chưa có). Token so trên dòng ĐÃ KHÓA trước khi xét no-op; UPDATE còn
 * ràng `updated_at <=> token`. No-op không DML nên `updated_at` giữ nguyên.
 *
 * Truy vấn chỉ đi qua connection được tiêm; ghi bằng query builder cơ sở để Laravel không tự đặt
 * `updated_at` (token chống ghi đè do SQL `NEXT_UPDATED_AT` sinh). Transaction: `OwnedTransaction`.
 */
final class AdminMovieService
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const ARCHIVED = 'archived';
    public const ALREADY_ARCHIVED = 'already_archived';
    public const RESTORED = 'restored';

    /** Các trường form, đúng thứ tự cột ghi. */
    public const FORM_FIELDS = [
        'title', 'title_en', 'original_title', 'overview', 'overview_en', 'duration_minutes',
        'release_date', 'age_rating', 'poster_path', 'poster_path_en', 'status',
    ];

    private const SQL_DATETIME = 'Y-m-d H:i:s.u';
    private const TOKEN_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\z/D';

    /** Title mới/được sửa ≤ 200 = `showtimes.movie_title_snapshot`; title cũ dài hơn vẫn đọc và giữ được. */
    private const MAX_NEW_TITLE_LENGTH = 200;
    private const MAX_TITLE_LENGTH = 255;
    private const MAX_ORIGINAL_TITLE_LENGTH = 255;
    private const MAX_OVERVIEW_BYTES = 65535;
    private const MAX_AGE_RATING_LENGTH = 16;
    private const MAX_POSTER_PATH_LENGTH = 500;
    private const MAX_DURATION_MINUTES = 65535;
    private const WRITABLE_STATUSES = ['draft', 'published'];

    /** Slug ≤ 200; chừa chỗ cho hậu tố `-xxxxxx` khi trùng. */
    private const MAX_SLUG_BASE_LENGTH = 190;
    private const MAX_SLUG_ATTEMPTS = 5;
    private const SLUG_INDEX = 'uq_movies_slug';
    private const MYSQL_DUPLICATE_KEY = 1062;

    /** Cột chi tiết quản trị: đủ cho form + token `updated_at`, không có tmdb_id/metadata/backdrop/trailer. */
    private const ADMIN_DETAIL_COLUMNS = [
        'id', 'slug', 'title', 'title_en', 'original_title', 'overview', 'overview_en', 'duration_minutes',
        'release_date', 'age_rating', 'poster_path', 'poster_path_en', 'status', 'created_at', 'updated_at',
    ];

    /** Cột danh sách quản trị; không đọc overview, ảnh, trailer, metadata. */
    private const ADMIN_LIST_COLUMNS = [
        'id', 'slug', 'title', 'original_title', 'duration_minutes',
        'release_date', 'age_rating', 'status', 'updated_at',
    ];

    /** Token `updated_at` mới: luôn lớn hơn token cũ; NULL cũ ⇒ giờ DB. */
    private const NEXT_UPDATED_AT = 'COALESCE(GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND), UTC_TIMESTAMP(6))';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Một trang danh sách phim quản trị, mọi `status`, mới tạo trước (`id DESC`, PK nên tất định).
     * Caller xin `per_page + 1` dòng để biết còn trang sau; không đếm tổng.
     *
     * @return list<array<string,mixed>>
     */
    public function findAdminPage(int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Admin movie pagination is outside the supported range.');
        }

        return array_map(
            static fn (object $row): array => (array) $row,
            $this->connection->table('movies')
                ->select(self::ADMIN_LIST_COLUMNS)
                ->orderByDesc('id')
                ->limit($limit)
                ->offset($offset)
                ->get()
                ->all()
        );
    }

    /**
     * Chi tiết phim cho admin (mọi status), đọc thường không khóa.
     *
     * @return array<string,mixed>|null
     */
    public function findAdminById(int $movieId): ?array
    {
        $row = $this->connection->table('movies')
            ->select(self::ADMIN_DETAIL_COLUMNS)
            ->where('id', $movieId)
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * @param array<string,string> $fields Mười một trường form dạng chuỗi.
     * @return array{outcome:string,movieId:int,slug:string,updatedAt:string}
     *
     * @throws MovieException Từ chối nghiệp vụ hoặc kết quả transaction không xác nhận được.
     * @throws PDOException   Lỗi storage trước commit, đã rollback.
     */
    public function create(array $fields): array
    {
        $row = $this->normalize($fields);
        $this->assertNewTitleLength($row['title']);

        $this->assertNoCallerTransaction(null);
        $pdo = $this->begin(null);

        $movieId = null;
        $opened = true;
        $dmlAttempted = false;
        try {
            $base = self::slugBase($row['title']);
            for ($attempt = 1; $movieId === null; $attempt++) {
                $slug = $attempt === 1 ? $base : $base . '-' . bin2hex(random_bytes(3));
                $dmlAttempted = true;
                try {
                    $movieId = $this->insertRow(['slug' => $slug] + $row);
                } catch (PDOException $e) {
                    // Chỉ thử lại khi chắc chắn là trùng UQ slug; lỗi khác (kể cả deadlock) đi ra ngoài.
                    if (!$this->isSlugCollision($e)) {
                        throw $e;
                    }
                    if ($attempt >= self::MAX_SLUG_ATTEMPTS) {
                        throw MovieException::of(
                            MovieException::SLUG_CONFLICT,
                            'Không sinh được slug chưa dùng sau ' . self::MAX_SLUG_ATTEMPTS . ' lần thử.',
                            ['attempts' => $attempt],
                            $e
                        );
                    }
                }
            }

            $written = $this->lockRow($movieId);
            $token = $written === null ? null : $this->storedMoment($written['updated_at'], $movieId);
            if ($token === null || (string) $written['status'] !== $row['status']) {
                throw MovieException::of(
                    MovieException::INCONSISTENT_STATE,
                    "Phim {$movieId} vừa tạo không đọc lại được đúng trạng thái.",
                    ['movie_id' => $movieId]
                );
            }

            $opened = false;
            $this->commitOrReport($pdo, $movieId, true);

            return [
                'outcome' => self::CREATED,
                'movieId' => $movieId,
                'slug' => (string) $written['slug'],
                'updatedAt' => $token,
            ];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReport($pdo, $e, $movieId, $dmlAttempted);
            }
            throw $e;
        }
    }

    /**
     * @param array<string,string> $fields Mười một trường form dạng chuỗi.
     * @return array{outcome:string,movieId:int,updatedAt:?string} `updatedAt` chỉ null khi `unchanged`
     *         trên dòng legacy chưa có updated_at.
     *
     * @throws MovieException
     * @throws PDOException
     */
    public function update(int $movieId, ?string $expectedUpdatedAt, array $fields): array
    {
        $this->assertMovieId($movieId);
        $this->assertToken($expectedUpdatedAt);
        $row = $this->normalize($fields);

        $this->assertNoCallerTransaction($movieId);
        $pdo = $this->begin($movieId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->lockCurrent($movieId, $expectedUpdatedAt);
            if ((string) $current['status'] === 'archived') {
                throw MovieException::of(
                    MovieException::ARCHIVED,
                    "Phim {$movieId} đã lưu trữ; không sửa được.",
                    ['movie_id' => $movieId]
                );
            }

            // Title cũ dài hơn 200 được giữ nguyên; chỉ title mới/được sửa bị giới hạn.
            if ($row['title'] !== (string) $current['title']) {
                $this->assertNewTitleLength($row['title']);
            }

            if ($row === $this->currentFields($current)) {
                $opened = false;
                $this->commitOrReport($pdo, $movieId, false);
                // Token hiện hành chính là token đã khớp dưới khóa (null với dòng legacy).
                return ['outcome' => self::UNCHANGED, 'movieId' => $movieId, 'updatedAt' => $expectedUpdatedAt];
            }

            // Ghi nhận TRƯỚC lời gọi DML vì execute() có thể đã gửi UPDATE rồi mới ném lỗi.
            $dmlAttempted = true;
            $affected = $this->updateRow($movieId, $expectedUpdatedAt, $row);
            $newToken = $this->assertWritten($movieId, $affected, $expectedUpdatedAt, null);

            $opened = false;
            $this->commitOrReport($pdo, $movieId, true);

            return ['outcome' => self::UPDATED, 'movieId' => $movieId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReport($pdo, $e, $movieId, $dmlAttempted);
            }
            throw $e;
        }
    }

    /**
     * @return array{outcome:string,movieId:int,updatedAt:?string} `updatedAt` chỉ null khi
     *         `already_archived` trên dòng legacy chưa có updated_at.
     *
     * @throws MovieException `HAS_ACTIVE_SHOWTIMES` mang `draft_showtimes`/`open_showtimes` trong context.
     * @throws PDOException
     */
    public function archive(int $movieId, ?string $expectedUpdatedAt): array
    {
        $this->assertMovieId($movieId);
        $this->assertToken($expectedUpdatedAt);

        $this->assertNoCallerTransaction($movieId);
        $pdo = $this->begin($movieId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->lockCurrent($movieId, $expectedUpdatedAt);

            // Statement mới sau khi đã khóa phim: thấy mọi suất writer khác đã commit.
            $active = $this->countActiveShowtimes($movieId);
            if ($active['draft'] > 0 || $active['open'] > 0) {
                throw MovieException::of(
                    MovieException::HAS_ACTIVE_SHOWTIMES,
                    "Phim {$movieId} còn {$active['draft']} suất draft và {$active['open']} suất open.",
                    ['movie_id' => $movieId, 'draft_showtimes' => $active['draft'], 'open_showtimes' => $active['open']]
                );
            }

            if ((string) $current['status'] === 'archived') {
                $opened = false;
                $this->commitOrReport($pdo, $movieId, false);
                return ['outcome' => self::ALREADY_ARCHIVED, 'movieId' => $movieId, 'updatedAt' => $expectedUpdatedAt];
            }

            $dmlAttempted = true;
            $affected = $this->updateRow($movieId, $expectedUpdatedAt, ['status' => 'archived']);
            $newToken = $this->assertWritten($movieId, $affected, $expectedUpdatedAt, 'archived');

            $opened = false;
            $this->commitOrReport($pdo, $movieId, true);

            return ['outcome' => self::ARCHIVED, 'movieId' => $movieId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReport($pdo, $e, $movieId, $dmlAttempted);
            }
            throw $e;
        }
    }

    /**
     * Đưa phim `archived` về `draft`; phim cần admin công bố lại mới hiện công khai. Phim đã lưu trữ
     * không còn suất draft/open (archive chặn) nên khôi phục không cần khóa suất.
     *
     * @return array{outcome:string,movieId:int,updatedAt:string}
     * @throws MovieException `NOT_ARCHIVED` khi phim không ở trạng thái lưu trữ.
     * @throws PDOException
     */
    public function restore(int $movieId, ?string $expectedUpdatedAt): array
    {
        $this->assertMovieId($movieId);
        $this->assertToken($expectedUpdatedAt);

        $this->assertNoCallerTransaction($movieId);
        $pdo = $this->begin($movieId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->lockCurrent($movieId, $expectedUpdatedAt);
            if ((string) $current['status'] !== 'archived') {
                throw MovieException::of(
                    MovieException::NOT_ARCHIVED,
                    "Phim {$movieId} không ở trạng thái lưu trữ.",
                    ['movie_id' => $movieId]
                );
            }

            $dmlAttempted = true;
            // updateRow() loại dòng archived, nên câu ghi riêng ràng ngược lại `status = 'archived'`.
            $affected = $this->connection->table('movies')
                ->where('id', $movieId)
                ->whereRaw('`updated_at` <=> ?', [$expectedUpdatedAt])
                ->where('status', 'archived')
                ->update(['status' => 'draft', 'updated_at' => $this->connection->raw(self::NEXT_UPDATED_AT)]);
            $newToken = $this->assertWritten($movieId, $affected, $expectedUpdatedAt, 'draft');

            $opened = false;
            $this->commitOrReport($pdo, $movieId, true);

            return ['outcome' => self::RESTORED, 'movieId' => $movieId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReport($pdo, $e, $movieId, $dmlAttempted);
            }
            throw $e;
        }
    }

    // ==============================================================
    // Dưới khóa
    // ==============================================================

    /** @return array<string,mixed> Dòng phim đã khóa, token đã khớp. */
    private function lockCurrent(int $movieId, ?string $expectedUpdatedAt): array
    {
        $current = $this->lockRow($movieId);
        if ($current === null) {
            throw MovieException::of(MovieException::NOT_FOUND, "Phim {$movieId} không tồn tại.", ['movie_id' => $movieId]);
        }
        if ($this->storedMoment($current['updated_at'], $movieId) !== $expectedUpdatedAt) {
            throw MovieException::of(
                MovieException::STALE,
                "Phim {$movieId} đã được sửa sau lần đọc của caller.",
                ['movie_id' => $movieId]
            );
        }
        return $current;
    }

    /** Đúng một dòng được ghi và đọc lại trong cùng transaction thấy token mới lớn hơn. */
    private function assertWritten(int $movieId, int $affected, ?string $previousToken, ?string $expectedStatus): string
    {
        if ($affected !== 1) {
            throw MovieException::of(
                MovieException::INCONSISTENT_STATE,
                "Phim {$movieId} không cập nhật được chính xác một dòng dưới khóa (ảnh hưởng {$affected}).",
                ['movie_id' => $movieId, 'affected' => $affected]
            );
        }

        $written = $this->lockRow($movieId);
        $token = $written === null ? null : $this->storedMoment($written['updated_at'], $movieId);
        if (
            $token === null
            || ($previousToken !== null && !($token > $previousToken))
            || ($expectedStatus !== null && (string) $written['status'] !== $expectedStatus)
        ) {
            throw MovieException::of(
                MovieException::INCONSISTENT_STATE,
                "Phim {$movieId} không có token mới hợp lệ sau khi ghi.",
                ['movie_id' => $movieId]
            );
        }
        return $token;
    }

    /**
     * Mười một trường của dòng đã khóa, cùng dạng với kết quả `normalize()`.
     *
     * @param array<string,mixed> $current
     * @return array<string,string|int|null>
     */
    private function currentFields(array $current): array
    {
        // Chuỗi rỗng legacy tương đương null như normalize() hiểu, để không sinh ghi giả.
        $nullable = static fn (mixed $value): ?string => $value === null || trim((string) $value) === '' ? null : (string) $value;

        return [
            'title' => (string) $current['title'],
            'title_en' => $nullable($current['title_en']),
            'original_title' => $nullable($current['original_title']),
            'overview' => $nullable($current['overview']),
            'overview_en' => $nullable($current['overview_en']),
            'duration_minutes' => (int) $current['duration_minutes'],
            'release_date' => $nullable($current['release_date']),
            'age_rating' => $nullable($current['age_rating']),
            'poster_path' => $nullable($current['poster_path']),
            'poster_path_en' => $nullable($current['poster_path_en']),
            'status' => (string) $current['status'],
        ];
    }

    // ==============================================================
    // SQL (chỉ qua connection được tiêm)
    // ==============================================================

    /** @return array<string,mixed>|null Dòng phim khóa `FOR UPDATE`; caller đang trong transaction. */
    private function lockRow(int $movieId): ?array
    {
        $row = $this->connection->table('movies')
            ->select(self::ADMIN_DETAIL_COLUMNS)
            ->where('id', $movieId)
            ->lockForUpdate()
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Chèn phim từ form; cột ngoài form để NULL. Trùng `uq_movies_slug` nổi lên dạng PDOException 1062
     * (QueryException giữ `errorInfo`) để create() quyết định thử slug khác.
     *
     * @param array<string,string|int|null> $row
     */
    private function insertRow(array $row): int
    {
        $now = $this->connection->raw('UTC_TIMESTAMP(6)');

        return (int) $this->connection->table('movies')->insertGetId(
            $row + ['created_at' => $now, 'updated_at' => $now]
        );
    }

    /**
     * Ghi các cột cho trước (mười một trường form, hoặc chỉ `status` khi archive); slug và cột ngoài form
     * giữ nguyên. Ràng `updated_at <=> token` và `status <> 'archived'` để writer ngoài protocol khóa
     * cũng không lọt. Token mới luôn lớn hơn token cũ (kể cả khi đồng hồ DB lùi).
     *
     * @param array<string,string|int|null> $columns
     */
    private function updateRow(int $movieId, ?string $expectedUpdatedAt, array $columns): int
    {
        return $this->connection->table('movies')
            ->where('id', $movieId)
            ->whereRaw('`updated_at` <=> ?', [$expectedUpdatedAt])
            ->where('status', '<>', 'archived')
            ->update($columns + ['updated_at' => $this->connection->raw(self::NEXT_UPDATED_AT)]);
    }

    /**
     * Số suất `draft` và `open` của phim; đọc thường sau khi đã khóa dòng phim dưới READ COMMITTED
     * nên thấy mọi suất đã commit của writer tuân thủ protocol.
     *
     * @return array{draft:int,open:int}
     */
    private function countActiveShowtimes(int $movieId): array
    {
        $row = $this->connection->table('showtimes')
            ->selectRaw('COALESCE(SUM(status = ?), 0) AS draft_count, COALESCE(SUM(status = ?), 0) AS open_count', ['draft', 'open'])
            ->where('movie_id', $movieId)
            ->whereIn('status', ['draft', 'open'])
            ->first();

        return ['draft' => (int) ($row->draft_count ?? 0), 'open' => (int) ($row->open_count ?? 0)];
    }

    // ==============================================================
    // Validate — input (trước mọi SQL)
    // ==============================================================

    /**
     * @param array<string,string> $fields
     * @return array{title:string,title_en:?string,original_title:?string,overview:?string,overview_en:?string,
     *               duration_minutes:int,release_date:?string,age_rating:?string,poster_path:?string,
     *               poster_path_en:?string,status:string}
     */
    private function normalize(array $fields): array
    {
        foreach (self::FORM_FIELDS as $field) {
            if (!isset($fields[$field]) || !is_string($fields[$field]) || !mb_check_encoding($fields[$field], 'UTF-8')) {
                throw $this->invalid($field, "{$field} phải là chuỗi UTF-8.");
            }
        }

        $title = $fields['title'];
        if (trim($title) === '' || $this->hasControlCharacters($title, false)) {
            throw $this->invalid('title', 'title không được rỗng hoặc chứa ký tự điều khiển.');
        }
        if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            throw $this->invalid('title', 'title vượt cột VARCHAR(' . self::MAX_TITLE_LENGTH . ').');
        }

        $status = $fields['status'];
        if (!in_array($status, self::WRITABLE_STATUSES, true)) {
            // `archived` chỉ đi qua archive() có kiểm suất; giá trị khác không hợp lệ.
            throw $this->invalid('status', 'status chỉ nhận draft hoặc published.');
        }

        return [
            'title' => $title,
            'title_en' => $this->optionalLine('title_en', $fields['title_en'], self::MAX_NEW_TITLE_LENGTH),
            'original_title' => $this->optionalLine('original_title', $fields['original_title'], self::MAX_ORIGINAL_TITLE_LENGTH),
            'overview' => $this->optionalOverview('overview', $fields['overview']),
            'overview_en' => $this->optionalOverview('overview_en', $fields['overview_en']),
            'duration_minutes' => $this->durationMinutes($fields['duration_minutes']),
            'release_date' => $this->optionalDate($fields['release_date']),
            'age_rating' => $this->optionalLine('age_rating', $fields['age_rating'], self::MAX_AGE_RATING_LENGTH),
            'poster_path' => $this->optionalPosterPath('poster_path', $fields['poster_path']),
            'poster_path_en' => $this->optionalPosterPath('poster_path_en', $fields['poster_path_en']),
            'status' => $status,
        ];
    }

    private function assertNewTitleLength(string $title): void
    {
        if (mb_strlen($title) > self::MAX_NEW_TITLE_LENGTH) {
            throw $this->invalid('title', 'title mới hoặc được sửa tối đa ' . self::MAX_NEW_TITLE_LENGTH . ' ký tự.');
        }
    }

    /** Chuỗi một dòng tùy chọn: rỗng/toàn khoảng trắng ⇒ null; giữ nguyên giá trị nếu có nội dung. */
    private function optionalLine(string $field, string $value, int $maxLength): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        if ($this->hasControlCharacters($value, false) || mb_strlen($value) > $maxLength) {
            throw $this->invalid($field, "{$field} tối đa {$maxLength} ký tự, không chứa ký tự điều khiển.");
        }
        return $value;
    }

    private function optionalOverview(string $field, string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        if ($this->hasControlCharacters($value, true) || strlen($value) > self::MAX_OVERVIEW_BYTES) {
            throw $this->invalid($field, "{$field} tối đa " . self::MAX_OVERVIEW_BYTES . ' byte, chỉ cho xuống dòng/tab.');
        }
        return $value;
    }

    private function durationMinutes(string $value): int
    {
        if (preg_match('/\A[1-9][0-9]{0,4}\z/D', $value) !== 1 || (int) $value > self::MAX_DURATION_MINUTES) {
            throw $this->invalid('duration_minutes', 'duration_minutes phải là số nguyên 1..' . self::MAX_DURATION_MINUTES . '.');
        }
        return (int) $value;
    }

    /** `YYYY-MM-DD` là ngày có thật trong miền DATE của MySQL; rỗng ⇒ null. */
    private function optionalDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $parts = [];
        if (
            preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $value, $parts) !== 1
            || (int) $parts[1] < 1000
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            throw $this->invalid('release_date', 'release_date phải là ngày hợp lệ dạng YYYY-MM-DD.');
        }
        return $value;
    }

    /**
     * Đường dẫn tương đối của site (`/…`, không `//`) hoặc URL http(s) tuyệt đối. Không fetch,
     * không kiểm ảnh tồn tại; mọi scheme khác (javascript:, data:, …) bị từ chối.
     */
    private function optionalPosterPath(string $field, string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $valid = mb_strlen($value) <= self::MAX_POSTER_PATH_LENGTH
            && preg_match('/[\s\\\\\x00-\x1F\x7F]/u', $value) !== 1
            && (preg_match('#\A/(?!/)#', $value) === 1 || $this->isHttpUrl($value));
        if (!$valid) {
            throw $this->invalid($field, "{$field} phải là đường dẫn bắt đầu bằng / hoặc URL http(s), tối đa "
                . self::MAX_POSTER_PATH_LENGTH . ' ký tự.');
        }
        return $value;
    }

    /**
     * URL http(s) tuyệt đối có authority `host[:port]` hợp lệ: host là hostname gồm các nhãn
     * chữ/số Unicode (cho phép IDN, dấu kết hợp, gạch nối không ở đầu/cuối nhãn, tối đa 63 ký tự)
     * với một dấu chấm cuối tùy chọn, hoặc IPv6 trong `[]`; port 1..65535 nếu có; không userinfo.
     * `parse_url()` phải đọc ra đúng scheme/host/port đó để không lệch parser. Lưu URL gốc, không
     * chuyển punycode (không có ext-intl) nên độ dài nhãn đếm theo ký tự, không theo dạng ACE.
     * Khớp `safePosterUrl()` trong `admin-movies.js`.
     */
    private function isHttpUrl(string $value): bool
    {
        $parts = [];
        if (preg_match('#\A(https?)://([^/?\#]*)(?:[/?\#].*)?\z#isD', $value, $parts) !== 1) {
            return false;
        }
        $authority = $parts[2];
        $hostPort = [];
        if (
            preg_match('/\A(\[[^\]]+\]|[^:\[\]@]+)(?::([0-9]{1,5}))?\z/D', $authority, $hostPort) !== 1
            || (isset($hostPort[2]) && ((int) $hostPort[2] < 1 || (int) $hostPort[2] > 65535))
        ) {
            return false;
        }
        $host = $hostPort[1];
        $hostValid = $host[0] === '['
            ? filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            : mb_strlen($host) <= 254
                && preg_match(
                    '/\A[\p{L}\p{N}](?:[\p{L}\p{N}\p{M}-]{0,61}[\p{L}\p{N}\p{M}])?'
                    . '(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}\p{M}-]{0,61}[\p{L}\p{N}\p{M}])?)*\.?\z/uD',
                    $host
                ) === 1;
        if (!$hostValid) {
            return false;
        }

        $parsed = parse_url($value);
        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === strtolower($parts[1])
            && strtolower((string) ($parsed['host'] ?? '')) === strtolower($host)
            && ($parsed['port'] ?? null) === (isset($hostPort[2]) ? (int) $hostPort[2] : null)
            && !isset($parsed['user'])
            && !isset($parsed['pass']);
    }

    /** Ký tự điều khiển C0/C1 (overview được phép \t \n \r). */
    private function hasControlCharacters(string $value, bool $allowLineBreaks): bool
    {
        $pattern = $allowLineBreaks ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{80}-\x{9F}]/u' : '/[\x00-\x1F\x7F\x{80}-\x{9F}]/u';
        return preg_match($pattern, $value) === 1;
    }

    private function assertMovieId(int $movieId): void
    {
        if ($movieId <= 0) {
            throw new InvalidArgumentException('movieId phải là số nguyên dương.');
        }
    }

    private function assertToken(?string $token): void
    {
        if ($token === null) {
            return;
        }
        $parsed = preg_match(self::TOKEN_PATTERN, $token) === 1
            ? DateTimeImmutable::createFromFormat('!' . self::SQL_DATETIME, $token, new DateTimeZone('UTC'))
            : false;
        if ($parsed === false || $parsed->format(self::SQL_DATETIME) !== $token) {
            throw new InvalidArgumentException('expected_updated_at phải là DATETIME(6) UTC dạng Y-m-d H:i:s.uuuuuu.');
        }
    }

    private function invalid(string $field, string $message): MovieException
    {
        return MovieException::of(MovieException::INVALID_INPUT, $message, ['field' => $field]);
    }

    // ==============================================================
    // Slug
    // ==============================================================

    /** Slug ASCII từ title: bỏ dấu tiếng Việt, gộp ký tự khác chữ/số thành `-`; rỗng ⇒ `phim`. Dùng cả khi nhập TMDB. */
    public static function slugBase(string $title): string
    {
        $slug = mb_strtolower($title, 'UTF-8');
        $slug = (string) preg_replace(
            ['/[àáạảãâầấậẩẫăằắặẳẵ]/u', '/[èéẹẻẽêềếệểễ]/u', '/[ìíịỉĩ]/u', '/[òóọỏõôồốộổỗơờớợởỡ]/u',
             '/[ùúụủũưừứựửữ]/u', '/[ỳýỵỷỹ]/u', '/đ/u', '/\p{Mn}+/u'],
            ['a', 'e', 'i', 'o', 'u', 'y', 'd', ''],
            $slug
        );
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        $slug = rtrim(substr($slug, 0, self::MAX_SLUG_BASE_LENGTH), '-');

        return $slug === '' ? 'phim' : $slug;
    }

    private function isSlugCollision(PDOException $e): bool
    {
        $info = $e->errorInfo;
        return is_array($info)
            && (int) ($info[1] ?? 0) === self::MYSQL_DUPLICATE_KEY
            && str_contains((string) ($info[2] ?? ''), self::SLUG_INDEX);
    }

    // ==============================================================
    // Chuẩn hoá thời gian
    // ==============================================================

    /** DATETIME(6) đọc từ DB → `Y-m-d H:i:s.uuuuuu`, hoặc null. */
    private function storedMoment(mixed $value, int $movieId): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
                $moment = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
                $errors = DateTimeImmutable::getLastErrors();
                if ($moment !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                    return $moment->format(self::SQL_DATETIME);
                }
            }
        }

        throw MovieException::of(
            MovieException::INCONSISTENT_STATE,
            "Phim {$movieId} có updated_at sai định dạng DATETIME.",
            ['movie_id' => $movieId]
        );
    }

    // ==============================================================
    // Transaction
    // ==============================================================

    private function assertNoCallerTransaction(?int $movieId): void
    {
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw MovieException::of(
                MovieException::CALLER_TRANSACTION,
                'AdminMovieService sở hữu transaction nên không chạy được trong transaction của caller.',
                ['movie_id' => $movieId]
            );
        }
    }

    private function begin(?int $movieId): PDO
    {
        try {
            return OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw MovieException::of(
                MovieException::ROLLBACK_FAILED,
                'Rollback ghi phim thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
                [
                    'movie_id' => $movieId,
                    'dml_attempted' => false,
                    'rollback_error' => $cleanup->getPrevious()?->getMessage(),
                    'original_error' => $cleanup->original->getMessage(),
                ],
                $cleanup->getPrevious()
            );
        } catch (Throwable $beginFailure) {
            throw MovieException::of(
                MovieException::TRANSACTION_BEGIN_FAILED,
                'Không mở được transaction ghi phim; dữ liệu không đổi.',
                ['movie_id' => $movieId, 'begin_error' => $beginFailure->getMessage()],
                $beginFailure
            );
        }
    }

    /**
     * Commit lỗi khi đã ghi ⇒ CHƯA BIẾT dữ liệu đã lưu hay chưa (không retry); commit lỗi
     * khi không ghi gì ⇒ dữ liệu chắc chắn không đổi. Cả hai trường hợp connection đã bị ngắt.
     */
    private function commitOrReport(PDO $pdo, ?int $movieId, bool $hasWrites): void
    {
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $commitFailure) {
            throw MovieException::of(
                $hasWrites ? MovieException::COMMIT_OUTCOME_UNKNOWN : MovieException::TRANSACTION_CLOSE_FAILED,
                $hasWrites
                    ? 'Commit ghi phim không xác nhận được; chưa biết đã lưu hay chưa. KHÔNG retry, KHÔNG dùng lại connection này.'
                    : 'Không đóng được transaction không ghi; dữ liệu không đổi. KHÔNG dùng lại connection này.',
                [
                    'movie_id' => $movieId,
                    'has_writes' => $hasWrites,
                    'commit_error' => $commitFailure->getMessage(),
                ],
                $commitFailure
            );
        }
    }

    /** DB đã tự rollback (vd deadlock) thì chỉ ngắt connection và để lỗi gốc đi tiếp. */
    private function rollbackOrReport(PDO $pdo, Throwable $original, ?int $movieId, bool $dmlAttempted): void
    {
        try {
            OwnedTransaction::rollBack($this->connection, $pdo);
        } catch (Throwable $rollbackFailure) {
            throw MovieException::of(
                MovieException::ROLLBACK_FAILED,
                'Rollback ghi phim thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
                [
                    'movie_id' => $movieId,
                    'dml_attempted' => $dmlAttempted,
                    'rollback_error' => $rollbackFailure->getMessage(),
                    'original_error' => $original->getMessage(),
                ],
                $rollbackFailure
            );
        }
    }
}
