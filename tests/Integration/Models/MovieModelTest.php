<?php

declare(strict_types=1);

namespace App\Tests\Integration\Models;

use App\Core\Database;
use App\Legacy\Models\Movie;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Movie — hợp đồng truy xuất phim: `findNowShowing()` (Task 4.1, trang chủ),
 * `findPublishedBySlug()` + `findBookableShowtimes()` (Task 4.2, trang chi tiết).
 *
 * Quy tắc kiểm chứng:
 * - Chạy trên MySQL thật (`cinema_booking_test`).
 * - Guard tên DB TRƯỚC mọi DML.
 * - Fixture do chính test tạo trong transaction, ROLLBACK ở tearDown —
 *   không phụ thuộc seed, dữ liệu dư, thời điểm seed hay số phim có sẵn.
 * - Mọi giá trị fixture có tiền tố 'movietest-' để không đụng dữ liệu khác;
 *   assertion chỉ xét các dòng thuộc prefix này.
 */
final class MovieModelTest extends TestCase
{
    /** Mốc thời gian cố định cho mọi assertion (UTC). */
    private const AS_OF = '2026-06-01 12:00:00';

    private const PREFIX = 'movietest-';

    /**
     * Hậu tố ngẫu nhiên cho mã cinema — tránh đụng `uq_cinemas_code` nếu
     * một lần chạy trước bị bỏ dở và còn sót dòng.
     */
    private static string $runSuffix;

    private PDO $pdo;
    private Movie $model;
    private int $cinemaId;
    private int $roomId;

    public static function setUpBeforeClass(): void
    {
        self::$runSuffix = bin2hex(random_bytes(4));
    }

    protected function setUp(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = 'cinema_booking_test';
        $database = new Database($config);
        $this->pdo = $database->pdo();

        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            'cinema_booking_test',
            $actual,
            "Phải chạy trên cinema_booking_test, đang chạy trên '{$actual}'"
        );

        $this->model = new Movie($database);

        $this->pdo->beginTransaction();
        try {
            $this->cinemaId = $this->createCinema();
            $this->roomId = $this->createRoom();
        } catch (\Throwable $e) {
            // setUp lỗi thì PHPUnit KHÔNG gọi tearDown → tự rollback để
            // không rò transaction mở sang test sau.
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    // ==============================================================
    // Hành vi lọc
    // ==============================================================

    public function testPublishedMovieWithValidOpenShowtimeIsReturned(): void
    {
        $slug = self::PREFIX . 'valid';
        $this->createMovie($slug, 'published', '2026-01-15');
        $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');

        $this->assertContains(
            $slug,
            $this->foundSlugs(),
            'Phim published + suất open, cửa sổ bán đang mở, suất chưa bắt đầu '
            . 'phải được trả về'
        );
    }

    public function testDraftMovieIsNotReturnedEvenWithValidShowtime(): void
    {
        $slug = self::PREFIX . 'draft';
        $this->createMovie($slug, 'draft', '2026-01-15');
        $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'Phim status=draft không được trả về'
        );
    }

    public function testPublishedMovieWithoutAnyShowtimeIsNotReturned(): void
    {
        $slug = self::PREFIX . 'no-showtime';
        $this->createMovie($slug, 'published', '2026-01-15');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'Phim published nhưng không có suất nào không được trả về'
        );
    }

    public function testClosedShowtimeDoesNotMakeMovieQualify(): void
    {
        $slug = self::PREFIX . 'closed-showtime';
        $this->createMovie($slug, 'published', '2026-01-15');
        $this->createShowtime($slug, 'closed', '-1 hour', '+1 hour', '+2 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'Suất status=closed không đủ điều kiện để phim được coi là đang chiếu'
        );
    }

    public function testCancelledShowtimeDoesNotMakeMovieQualify(): void
    {
        $slug = self::PREFIX . 'cancelled-showtime';
        $this->createMovie($slug, 'published', '2026-01-15');
        $this->createShowtime($slug, 'cancelled', '-1 hour', '+1 hour', '+2 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'Suất status=cancelled không đủ điều kiện để phim được coi là đang chiếu'
        );
    }

    public function testSalesOpenExactlyAtAsOfIsAccepted(): void
    {
        $slug = self::PREFIX . 'open-at-asof';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_open_at = asOf (biên) → cửa sổ bán ĐÃ mở tại mốc đánh giá.
        $this->createShowtime($slug, 'open', self::AS_OF, '+1 hour', '+2 hours');

        $this->assertContains(
            $slug,
            $this->foundSlugs(),
            'sales_open_at = asOf phải được chấp nhận (đã mở bán tại mốc đánh giá)'
        );
    }

    public function testSalesCloseExactlyAtAsOfIsRejected(): void
    {
        $slug = self::PREFIX . 'close-at-asof';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_close_at = asOf → cửa sổ bán đã đóng tại mốc đánh giá.
        $this->createShowtime($slug, 'open', '-2 hours', self::AS_OF, '+2 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'sales_close_at = asOf phải bị loại (cửa sổ bán đã đóng)'
        );
    }

    public function testStartsAtExactlyAtAsOfIsRejected(): void
    {
        $slug = self::PREFIX . 'starts-at-asof';
        $this->createMovie($slug, 'published', '2026-01-15');
        // starts_at = asOf → suất đã bắt đầu, không còn là suất sắp chiếu.
        $this->createShowtime($slug, 'open', '-2 hours', '-1 hour', self::AS_OF);

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'starts_at = asOf phải bị loại (suất đã bắt đầu)'
        );
    }

    public function testSalesWindowNotYetOpenIsRejected(): void
    {
        $slug = self::PREFIX . 'not-yet-open';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_open_at > asOf → chưa mở bán.
        $this->createShowtime($slug, 'open', '+1 hour', '+2 hours', '+3 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'Cửa sổ bán chưa mở (sales_open_at > asOf) phải bị loại'
        );
    }

    public function testSalesWindowAlreadyClosedIsRejected(): void
    {
        $slug = self::PREFIX . 'already-closed';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_close_at < asOf → đã đóng bán.
        $this->createShowtime($slug, 'open', '-4 hours', '-3 hours', '+2 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'Cửa sổ bán đã đóng (sales_close_at < asOf) phải bị loại'
        );
    }

    public function testNullSalesOpenAtIsRejected(): void
    {
        $slug = self::PREFIX . 'null-sales-open';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_open_at NULL → không xác định được mốc mở bán → không đủ điều kiện.
        $this->createShowtime($slug, 'open', null, '+1 hour', '+2 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'sales_open_at NULL phải bị loại'
        );
    }

    public function testNullSalesCloseAtIsRejected(): void
    {
        $slug = self::PREFIX . 'null-sales-close';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_close_at NULL → không xác định được mốc đóng bán → không đủ điều kiện.
        $this->createShowtime($slug, 'open', '-1 hour', null, '+2 hours');

        $this->assertNotContains(
            $slug,
            $this->foundSlugs(),
            'sales_close_at NULL phải bị loại'
        );
    }

    public function testMovieWithSeveralValidShowtimesIsReturnedOnlyOnce(): void
    {
        $slug = self::PREFIX . 'multi-showtime';
        $this->createMovie($slug, 'published', '2026-01-15');
        $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');
        $this->createShowtime($slug, 'open', '-1 hour', '+3 hours', '+4 hours');

        $this->assertSame(
            1,
            $this->countSlug($slug),
            'Một phim nhiều suất hợp lệ chỉ được trả về đúng 1 dòng'
        );
    }

    public function testInvalidShowtimeDoesNotHideValidShowtimeOfSameMovie(): void
    {
        $slug = self::PREFIX . 'mixed-showtime';
        $this->createMovie($slug, 'published', '2026-01-15');
        // Suất không hợp lệ (đã đóng bán)…
        $this->createShowtime($slug, 'open', '-4 hours', '-3 hours', '+2 hours');
        // …không được che mất suất hợp lệ của cùng phim.
        $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');

        $this->assertContains(
            $slug,
            $this->foundSlugs(),
            'Một suất không hợp lệ không được che mất suất hợp lệ khác của cùng phim'
        );
    }

    // ==============================================================
    // Thứ tự kết quả
    // ==============================================================

    public function testResultIsOrderedByReleaseDateDescThenIdAsc(): void
    {
        // Fixture cố tình tạo theo thứ tự id tăng dần: c < a < b < d.
        // Id được capture để tiebreak "id ASC" được chứng minh bằng dữ liệu
        // thật, không phải bằng giả định "thứ tự insert == thứ tự id".
        $idC = $this->createMovie(self::PREFIX . 'ord-c', 'published', '2026-07-01');
        $idA = $this->createMovie(self::PREFIX . 'ord-a', 'published', '2026-03-01');
        $idB = $this->createMovie(self::PREFIX . 'ord-b', 'published', '2026-03-01');
        $idD = $this->createMovie(self::PREFIX . 'ord-d', 'published', null);

        $this->assertLessThan($idB, $idA, 'Fixture tiebreak: id(ord-a) phải nhỏ hơn id(ord-b)');

        foreach ([
            self::PREFIX . 'ord-c',
            self::PREFIX . 'ord-a',
            self::PREFIX . 'ord-b',
            self::PREFIX . 'ord-d',
        ] as $slug) {
            $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');
        }

        $expected = [
            self::PREFIX . 'ord-c', // release_date mới nhất
            self::PREFIX . 'ord-a', // cùng ngày → id nhỏ hơn đứng trước
            self::PREFIX . 'ord-b',
            self::PREFIX . 'ord-d', // release_date NULL → nằm cuối
        ];

        $this->assertSame(
            $expected,
            $this->foundSlugs(),
            'Thứ tự phải là release_date DESC, rồi id ASC; release_date NULL nằm cuối'
        );

        $this->assertSame(
            [$idC, $idA, $idB, $idD],
            $this->foundIds(),
            'Thứ tự id thực tế phải khớp với thứ tự slug kỳ vọng'
        );
    }

    // ==============================================================
    // Hợp đồng dữ liệu trả về
    // ==============================================================

    public function testReturnedRowExposesExplicitColumnsOnly(): void
    {
        $slug = self::PREFIX . 'columns';
        $this->createMovie($slug, 'published', '2026-02-20', 'Phim Kiểm Chứng');
        $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');

        $rows = array_values(array_filter(
            $this->model->findNowShowing($this->asOf()),
            static fn(array $r): bool => $r['slug'] === $slug
        ));

        $this->assertCount(1, $rows, 'Phải trả đúng 1 dòng cho fixture này');
        $row = $rows[0];

        $this->assertSame(
            [
                'id',
                'slug',
                'title',
                'original_title',
                'overview',
                'duration_minutes',
                'release_date',
                'age_rating',
                'poster_path',
                'backdrop_path',
                'trailer_key',
            ],
            array_keys($row),
            'Danh sách cột phải tường minh và ổn định (không SELECT *)'
        );
        $this->assertSame('Phim Kiểm Chứng', $row['title']);
        $this->assertSame('2026-02-20', (string) $row['release_date']);
    }

    // ==============================================================
    // findPublishedBySlug (Task 4.2)
    // ==============================================================

    public function testFindPublishedBySlugReturnsPublishedMovie(): void
    {
        $slug = self::PREFIX . 'detail-published';
        $this->createMovie($slug, 'published', '2026-01-15');

        $row = $this->model->findPublishedBySlug($slug);

        $this->assertNotNull($row, 'Phim published phải tìm được theo slug');
        $this->assertSame($slug, (string) $row['slug']);
    }

    public function testFindPublishedBySlugReturnsNullForDraftMovie(): void
    {
        $slug = self::PREFIX . 'detail-draft';
        $this->createMovie($slug, 'draft', '2026-01-15');

        $this->assertNull(
            $this->model->findPublishedBySlug($slug),
            'Phim draft phải trả null để controller trả 404'
        );
    }

    public function testFindPublishedBySlugReturnsNullForArchivedMovie(): void
    {
        $slug = self::PREFIX . 'detail-archived';
        $this->createMovie($slug, 'archived', '2026-01-15');

        $this->assertNull(
            $this->model->findPublishedBySlug($slug),
            'Phim archived phải trả null để controller trả 404'
        );
    }

    public function testFindPublishedBySlugReturnsNullWhenMovieDoesNotExist(): void
    {
        $this->assertNull($this->model->findPublishedBySlug(self::PREFIX . 'detail-missing'));
    }

    public function testFindPublishedBySlugReturnsMovieWithoutAnyShowtime(): void
    {
        // Khác findNowShowing: phim published KHÔNG có suất vẫn phải mở
        // được trang chi tiết (200 + "chưa có suất chiếu").
        $slug = self::PREFIX . 'detail-no-showtime';
        $this->createMovie($slug, 'published', '2026-01-15');

        $this->assertNotNull(
            $this->model->findPublishedBySlug($slug),
            'Phim published không có suất vẫn phải mở được trang chi tiết'
        );
    }

    // ==============================================================
    // findBookableShowtimes (Task 4.2)
    // ==============================================================

    public function testBookableShowtimesReturnsValidShowtimeWithCinemaAndRoom(): void
    {
        $slug = self::PREFIX . 'bookable';
        $this->createMovie($slug, 'published', '2026-01-15');
        $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');

        $rows = $this->bookableShowtimes($slug);

        $this->assertCount(1, $rows);
        $this->assertSame('Movie Test Cinema', (string) $rows[0]['cinema_name']);
        $this->assertSame('Movie Test Room', (string) $rows[0]['room_name']);
        $this->assertSame('MR' . self::$runSuffix, (string) $rows[0]['room_code']);
    }

    public function testBookableShowtimesRejectsClosedSalesWindowBoundary(): void
    {
        $slug = self::PREFIX . 'bookable-close-boundary';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_close_at = asOf → cửa sổ bán đã đóng.
        $this->createShowtime($slug, 'open', '-2 hours', self::AS_OF, '+2 hours');

        $this->assertSame([], $this->bookableShowtimes($slug));
    }

    public function testBookableShowtimesRejectsShowtimeStartingExactlyAtAsOf(): void
    {
        $slug = self::PREFIX . 'bookable-start-boundary';
        $this->createMovie($slug, 'published', '2026-01-15');
        // starts_at = asOf → suất đã bắt đầu.
        $this->createShowtime($slug, 'open', '-2 hours', '-1 hour', self::AS_OF);

        $this->assertSame([], $this->bookableShowtimes($slug));
    }

    public function testBookableShowtimesAcceptsSalesOpenExactlyAtAsOf(): void
    {
        $slug = self::PREFIX . 'bookable-open-boundary';
        $this->createMovie($slug, 'published', '2026-01-15');
        // sales_open_at = asOf → đã mở bán tại mốc đánh giá.
        $this->createShowtime($slug, 'open', self::AS_OF, '+1 hour', '+2 hours');

        $this->assertCount(1, $this->bookableShowtimes($slug));
    }

    public function testBookableShowtimesRejectsNullSalesBoundary(): void
    {
        $slug = self::PREFIX . 'bookable-null-sales';
        $this->createMovie($slug, 'published', '2026-01-15');
        $this->createShowtime($slug, 'open', null, '+1 hour', '+2 hours');
        $this->createShowtime($slug, 'open', '-1 hour', null, '+2 hours');

        $this->assertSame(
            [],
            $this->bookableShowtimes($slug),
            'sales NULL không đủ điều kiện để bán'
        );
    }

    public function testBookableShowtimesRejectsNonOpenStatus(): void
    {
        $slug = self::PREFIX . 'bookable-not-open';
        $this->createMovie($slug, 'published', '2026-01-15');
        foreach (['draft', 'closed', 'cancelled', 'completed'] as $status) {
            $this->createShowtime($slug, $status, '-1 hour', '+1 hour', '+2 hours');
        }

        $this->assertSame([], $this->bookableShowtimes($slug));
    }

    public function testBookableShowtimesAreOrderedByStartsAtThenId(): void
    {
        $slug = self::PREFIX . 'bookable-order';
        $this->createMovie($slug, 'published', '2026-01-15');

        // Fixture cố tình tạo ngược thứ tự thời gian; 2 suất trùng giờ để
        // tiebreaker `id ASC` được chứng minh bằng dữ liệu thật.
        $lateId = $this->createShowtime($slug, 'open', '-1 hour', '+4 hours', '+4 hours');
        $tie1Id = $this->createShowtime($slug, 'open', '-1 hour', '+2 hours', '+2 hours');
        $tie2Id = $this->createShowtime($slug, 'open', '-1 hour', '+2 hours', '+2 hours');

        $ids = array_map(static fn(array $r): int => (int) $r['id'], $this->bookableShowtimes($slug));

        $this->assertSame([$tie1Id, $tie2Id, $lateId], $ids);
    }

    public function testBookableShowtimesOnlyReturnsMovieOwnShowtimes(): void
    {
        $mine = self::PREFIX . 'bookable-mine';
        $other = self::PREFIX . 'bookable-other';
        $this->createMovie($mine, 'published', '2026-01-15');
        $this->createMovie($other, 'published', '2026-01-15');
        $this->createShowtime($other, 'open', '-1 hour', '+1 hour', '+2 hours');
        $this->createShowtime($mine, 'open', '-1 hour', '+1 hour', '+2 hours');

        $this->assertCount(
            1,
            $this->bookableShowtimes($mine),
            'Chỉ trả suất của chính phim, không lẫn suất phim khác cùng phòng'
        );
    }

    public function testBookableShowtimesDoesNotJoinShowtimeSeats(): void
    {
        // Bảng showtime_seats có FK bắt buộc về seat; tạo suất mà không có seat
        // là hợp lệ. Nếu Model nhét JOIN showtime_seats thì truy vấn vẫn chạy
        // (INNER JOIN chỉ lọc 0 dòng), nên test này chỉ khẳng định suất hợp lệ
        // vẫn hiện — không chứng minh vắng mặt của JOIN.
        $slug = self::PREFIX . 'bookable-no-seats';
        $this->createMovie($slug, 'published', '2026-01-15');
        $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');

        $this->assertCount(1, $this->bookableShowtimes($slug));
    }

    // ==============================================================
    // Helper
    // ==============================================================

    private function asOf(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::AS_OF, new DateTimeZone('UTC'));
    }

    /**
     * Suất bán được của 1 phim fixture, theo đúng thứ tự Model trả về.
     *
     * @return list<array<string,mixed>>
     */
    private function bookableShowtimes(string $movieSlug): array
    {
        $movieId = (int) $this->pdo->query(
            'SELECT id FROM movies WHERE slug = ' . $this->pdo->quote($movieSlug)
        )->fetchColumn();
        $this->assertGreaterThan(0, $movieId, "Không tìm thấy phim fixture {$movieSlug}");

        return $this->model->findBookableShowtimes($movieId, $this->asOf());
    }

    /**
     * Chỉ giữ các dòng thuộc fixture của test này, theo đúng thứ tự trả về.
     *
     * @return list<string>
     */
    private function foundSlugs(): array
    {
        $slugs = [];
        foreach ($this->model->findNowShowing($this->asOf()) as $row) {
            $slug = (string) $row['slug'];
            if (str_starts_with($slug, self::PREFIX)) {
                $slugs[] = $slug;
            }
        }
        return $slugs;
    }

    private function countSlug(string $slug): int
    {
        return count(array_filter(
            $this->foundSlugs(),
            static fn(string $s): bool => $s === $slug
        ));
    }

    /**
     * Id của các dòng fixture, theo đúng thứ tự trả về.
     *
     * @return list<int>
     */
    private function foundIds(): array
    {
        $ids = [];
        foreach ($this->model->findNowShowing($this->asOf()) as $row) {
            if (str_starts_with((string) $row['slug'], self::PREFIX)) {
                $ids[] = (int) $row['id'];
            }
        }
        return $ids;
    }

    private function createCinema(): int
    {
        $code = 'MOVIETEST-' . self::$runSuffix;
        $stmt = $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([$code, 'Movie Test Cinema', 'Test', 'Asia/Ho_Chi_Minh']);
        return (int) $this->pdo->lastInsertId();
    }

    private function createRoom(): int
    {
        $code = 'MR' . self::$runSuffix;
        $stmt = $this->pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version,
                                is_active, created_at, updated_at)
             VALUES (?, ?, ?, 1, 1, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([$this->cinemaId, $code, 'Movie Test Room']);
        return (int) $this->pdo->lastInsertId();
    }

    private function createMovie(
        string $slug,
        string $status,
        ?string $releaseDate,
        ?string $title = null
    ): int {
        $title ??= 'Phim ' . $slug;
        $stmt = $this->pdo->prepare(
            "INSERT INTO movies (slug, title, duration_minutes, release_date, status,
                                 created_at, updated_at)
             VALUES (?, ?, 100, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        );
        $stmt->execute([$slug, $title, $releaseDate, $status]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Tạo suất chiếu cho phim theo slug.
     *
     * @param string      $movieSlug    slug phim fixture
     * @param string      $status       showtimes.status
     * @param string|null $salesOpenAt  mốc mở bán: 'Y-m-d H:i:s.u' tuyệt đối
     *                                  (UTC) hoặc độ lệch so với AS_OF ('-1 hour')
     * @param string|null $salesCloseAt mốc đóng bán: cùng định dạng
     * @param string      $startsAt     giờ bắt đầu: cùng định dạng
     */
    private function createShowtime(
        string $movieSlug,
        string $status,
        ?string $salesOpenAt,
        ?string $salesCloseAt,
        string $startsAt
    ): int {
        $movieId = (int) $this->pdo->query(
            'SELECT id FROM movies WHERE slug = ' . $this->pdo->quote($movieSlug)
        )->fetchColumn();
        $this->assertGreaterThan(0, $movieId, "Không tìm thấy phim fixture {$movieSlug}");

        $open = $salesOpenAt === null ? null : $this->offset($salesOpenAt);
        $close = $salesCloseAt === null ? null : $this->offset($salesCloseAt);
        $starts = $this->offset($startsAt);
        $ends = $this->offsetFrom($starts, '+2 hours');
        $occupied = $this->offsetFrom($ends, '+30 minutes');

        $stmt = $this->pdo->prepare(
            "INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 100, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        );
        $stmt->execute([
            $movieId,
            $this->roomId,
            $starts,
            $ends,
            $occupied,
            $open,
            $close,
            $movieSlug,
            $status,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Độ lệch so với AS_OF (ví dụ '-1 hour') hoặc mốc tuyệt đối.
     *
     * Mốc tuyệt đối được chuẩn hoá về 'Y-m-d H:i:s.u' (khớp định dạng
     * bind của Model) nên test không phụ thuộc hằng số ở hai nơi khác nhau.
     */
    private function offset(string $value): string
    {
        if (preg_match('/^[+-]\d+ (hour|hours|minute|minutes|day|days)$/', $value) === 1) {
            return $this->offsetFrom(self::AS_OF, $value);
        }
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }

    private function offsetFrom(string $base, string $delta): string
    {
        $date = new DateTimeImmutable($base, new DateTimeZone('UTC'));
        return $date->modify($delta)->format('Y-m-d H:i:s.u');
    }
}
