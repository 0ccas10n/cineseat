<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Legacy\Models\Movie;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

/**
 * AdminMovieService — tạo, sửa và lưu trữ (xóa mềm) phim từ form quản trị (Task 5.2).
 *
 * Form chỉ ghi tám trường: title, original_title, overview, duration_minutes,
 * release_date, age_rating, poster_path, status (`draft`/`published`). Slug sinh
 * một lần lúc tạo và không bao giờ sửa; cột ngoài form (tmdb_id, metadata_*,
 * backdrop_path, trailer_key) không nằm trong câu ghi nên giữ nguyên.
 * `archived` chỉ ghi qua `archive()`; không có luồng khôi phục.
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
 */
final class AdminMovieService
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const ARCHIVED = 'archived';
    public const ALREADY_ARCHIVED = 'already_archived';

    /** Các trường form, đúng thứ tự cột ghi. */
    public const FORM_FIELDS = [
        'title', 'original_title', 'overview', 'duration_minutes',
        'release_date', 'age_rating', 'poster_path', 'status',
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

    private readonly Movie $movies;

    public function __construct(private readonly Database $database)
    {
        $this->movies = new Movie($database);
    }

    /**
     * @param array<string,string> $fields Tám trường form dạng chuỗi.
     * @return array{outcome:string,movieId:int,slug:string,updatedAt:string}
     *
     * @throws MovieException Từ chối nghiệp vụ hoặc kết quả transaction không xác nhận được.
     * @throws PDOException   Lỗi storage trước commit, đã rollback.
     */
    public function create(array $fields): array
    {
        $row = $this->normalize($fields);
        $this->assertNewTitleLength($row['title']);

        $pdo = $this->database->pdo();
        $this->assertNoCallerTransaction($pdo, null);
        $this->begin($pdo, null);

        $movieId = null;
        $opened = true;
        $dmlAttempted = false;
        try {
            $base = $this->slugBase($row['title']);
            for ($attempt = 1; $movieId === null; $attempt++) {
                $slug = $attempt === 1 ? $base : $base . '-' . bin2hex(random_bytes(3));
                $dmlAttempted = true;
                try {
                    $movieId = $this->movies->insertAdmin(['slug' => $slug] + $row);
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

            $written = $this->movies->lockAdminById($movieId);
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
            if ($opened && $pdo->inTransaction()) {
                $this->rollbackOrReport($pdo, $e, $movieId, $dmlAttempted);
            }
            throw $e;
        }
    }

    /**
     * @param array<string,string> $fields Tám trường form dạng chuỗi.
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

        $pdo = $this->database->pdo();
        $this->assertNoCallerTransaction($pdo, $movieId);
        $this->begin($pdo, $movieId);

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
            $affected = $this->movies->updateAdminFields($movieId, $expectedUpdatedAt, $row);
            $newToken = $this->assertWritten($movieId, $affected, $expectedUpdatedAt, null);

            $opened = false;
            $this->commitOrReport($pdo, $movieId, true);

            return ['outcome' => self::UPDATED, 'movieId' => $movieId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened && $pdo->inTransaction()) {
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

        $pdo = $this->database->pdo();
        $this->assertNoCallerTransaction($pdo, $movieId);
        $this->begin($pdo, $movieId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->lockCurrent($movieId, $expectedUpdatedAt);

            // Statement mới sau khi đã khóa phim: thấy mọi suất writer khác đã commit.
            $active = $this->movies->countActiveShowtimes($movieId);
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
            $affected = $this->movies->markArchived($movieId, $expectedUpdatedAt);
            $newToken = $this->assertWritten($movieId, $affected, $expectedUpdatedAt, 'archived');

            $opened = false;
            $this->commitOrReport($pdo, $movieId, true);

            return ['outcome' => self::ARCHIVED, 'movieId' => $movieId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened && $pdo->inTransaction()) {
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
        $current = $this->movies->lockAdminById($movieId);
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

        $written = $this->movies->lockAdminById($movieId);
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
     * Tám trường của dòng đã khóa, cùng dạng với kết quả `normalize()`.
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
            'original_title' => $nullable($current['original_title']),
            'overview' => $nullable($current['overview']),
            'duration_minutes' => (int) $current['duration_minutes'],
            'release_date' => $nullable($current['release_date']),
            'age_rating' => $nullable($current['age_rating']),
            'poster_path' => $nullable($current['poster_path']),
            'status' => (string) $current['status'],
        ];
    }

    // ==============================================================
    // Validate — input (trước mọi SQL)
    // ==============================================================

    /**
     * @param array<string,string> $fields
     * @return array{title:string,original_title:?string,overview:?string,duration_minutes:int,
     *               release_date:?string,age_rating:?string,poster_path:?string,status:string}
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
            'original_title' => $this->optionalLine('original_title', $fields['original_title'], self::MAX_ORIGINAL_TITLE_LENGTH),
            'overview' => $this->optionalOverview($fields['overview']),
            'duration_minutes' => $this->durationMinutes($fields['duration_minutes']),
            'release_date' => $this->optionalDate($fields['release_date']),
            'age_rating' => $this->optionalLine('age_rating', $fields['age_rating'], self::MAX_AGE_RATING_LENGTH),
            'poster_path' => $this->optionalPosterPath($fields['poster_path']),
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

    private function optionalOverview(string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        if ($this->hasControlCharacters($value, true) || strlen($value) > self::MAX_OVERVIEW_BYTES) {
            throw $this->invalid('overview', 'overview tối đa ' . self::MAX_OVERVIEW_BYTES . ' byte, chỉ cho xuống dòng/tab.');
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
    private function optionalPosterPath(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $valid = mb_strlen($value) <= self::MAX_POSTER_PATH_LENGTH
            && preg_match('/[\s\\\\\x00-\x1F\x7F]/u', $value) !== 1
            && (preg_match('#\A/(?!/)#', $value) === 1 || $this->isHttpUrl($value));
        if (!$valid) {
            throw $this->invalid('poster_path', 'poster_path phải là đường dẫn bắt đầu bằng / hoặc URL http(s), tối đa '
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
            throw new \InvalidArgumentException('movieId phải là số nguyên dương.');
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
            throw new \InvalidArgumentException('expected_updated_at phải là DATETIME(6) UTC dạng Y-m-d H:i:s.uuuuuu.');
        }
    }

    private function invalid(string $field, string $message): MovieException
    {
        return MovieException::of(MovieException::INVALID_INPUT, $message, ['field' => $field]);
    }

    // ==============================================================
    // Slug
    // ==============================================================

    /** Slug ASCII từ title: bỏ dấu tiếng Việt, gộp ký tự khác chữ/số thành `-`; rỗng ⇒ `phim`. */
    private function slugBase(string $title): string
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

    private function assertNoCallerTransaction(PDO $pdo, ?int $movieId): void
    {
        if ($pdo->inTransaction()) {
            throw MovieException::of(
                MovieException::CALLER_TRANSACTION,
                'AdminMovieService sở hữu transaction nên không chạy được trong transaction của caller.',
                ['movie_id' => $movieId]
            );
        }
    }

    private function begin(PDO $pdo, ?int $movieId): void
    {
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            if ($pdo->beginTransaction() !== true) {
                throw new PDOException('PDO::beginTransaction() returned false.');
            }
        } catch (Throwable $beginFailure) {
            if ($pdo->inTransaction()) {
                $this->rollbackOrReport($pdo, $beginFailure, $movieId, false);
            }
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
     * khi không ghi gì ⇒ dữ liệu chắc chắn không đổi.
     */
    private function commitOrReport(PDO $pdo, ?int $movieId, bool $hasWrites): void
    {
        try {
            if ($pdo->commit() !== true) {
                throw new PDOException('PDO::commit() returned false.');
            }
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

    private function rollbackOrReport(PDO $pdo, Throwable $original, ?int $movieId, bool $dmlAttempted): void
    {
        try {
            if ($pdo->rollBack() !== true) {
                throw new PDOException('PDO::rollBack() returned false.');
            }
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
