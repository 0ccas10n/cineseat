<?php

declare(strict_types=1);

namespace App\Tests\Feature\Catalog;

use App\Services\Catalog\PublicCatalogService;
use App\Tests\Feature\Models\ModelTestCase;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PublicCatalogService — truy vấn đọc công khai trên MySQL thật.
 *
 * Phần lớn ca port từ `MovieModelTest` (giữ assertion). Fixture nằm trong transaction của
 * `ModelTestCase` và rollback ở tearDown; assertion chỉ xét dòng có tiền tố 'movietest-'.
 */
final class PublicCatalogServiceTest extends ModelTestCase
{
    /** Mốc thời gian cố định cho mọi assertion (UTC). */
    private const AS_OF = '2026-06-01 12:00:00';

    private const PREFIX = 'movietest-';

    private PDO $pdo;
    private PublicCatalogService $service;
    private string $runSuffix;
    private int $cinemaId;
    private int $roomId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = $this->transactionPdo;
        // Chỉ ảnh hưởng truy vấn PDO thô của test; Laravel đặt fetch mode theo từng statement.
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->service = new PublicCatalogService();
        $this->runSuffix = bin2hex(random_bytes(4));
        $this->cinemaId = $this->createCinema();
        $this->roomId = $this->createRoom();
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
            $this->service->nowShowing($this->asOf()),
            static fn(array $r): bool => $r['slug'] === $slug
        ));

        $this->assertCount(1, $rows, 'Phải trả đúng 1 dòng cho fixture này');
        $row = $rows[0];

        $this->assertSame(
            [
                'id',
                'slug',
                'title',
                'title_en',
                'original_title',
                'overview',
                'overview_en',
                'duration_minutes',
                'release_date',
                'age_rating',
                'poster_path',
                'poster_path_en',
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

        $row = $this->service->publishedMovieBySlug($slug);

        $this->assertNotNull($row, 'Phim published phải tìm được theo slug');
        $this->assertSame($slug, (string) $row['slug']);
    }

    public function testFindPublishedBySlugReturnsNullForDraftMovie(): void
    {
        $slug = self::PREFIX . 'detail-draft';
        $this->createMovie($slug, 'draft', '2026-01-15');

        $this->assertNull(
            $this->service->publishedMovieBySlug($slug),
            'Phim draft phải trả null để controller trả 404'
        );
    }

    public function testFindPublishedBySlugReturnsNullForArchivedMovie(): void
    {
        $slug = self::PREFIX . 'detail-archived';
        $this->createMovie($slug, 'archived', '2026-01-15');

        $this->assertNull(
            $this->service->publishedMovieBySlug($slug),
            'Phim archived phải trả null để controller trả 404'
        );
    }

    public function testFindPublishedBySlugReturnsNullWhenMovieDoesNotExist(): void
    {
        $this->assertNull($this->service->publishedMovieBySlug(self::PREFIX . 'detail-missing'));
    }

    public function testFindPublishedBySlugReturnsMovieWithoutAnyShowtime(): void
    {
        // Khác findNowShowing: phim published KHÔNG có suất vẫn phải mở
        // được trang chi tiết (200 + "chưa có suất chiếu").
        $slug = self::PREFIX . 'detail-no-showtime';
        $this->createMovie($slug, 'published', '2026-01-15');

        $this->assertNotNull(
            $this->service->publishedMovieBySlug($slug),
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
        $this->assertSame('MR' . $this->runSuffix, (string) $rows[0]['room_code']);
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
    // Suất theo id, ghế, đồ ăn
    // ==============================================================

    public static function bookableBoundaries(): iterable
    {
        yield 'đang bán' => ['published', 'open', '-1 hour', '+1 hour', '+2 hours', true];
        yield 'mở bán đúng asOf' => ['published', 'open', self::AS_OF, '+1 hour', '+2 hours', true];
        yield 'chưa mở bán' => ['published', 'open', '+1 minute', '+1 hour', '+2 hours', false];
        yield 'đóng bán đúng asOf' => ['published', 'open', '-2 hours', self::AS_OF, '+2 hours', false];
        yield 'bắt đầu đúng asOf' => ['published', 'open', '-2 hours', '-1 hour', self::AS_OF, false];
        yield 'thiếu mốc mở bán' => ['published', 'open', null, '+1 hour', '+2 hours', false];
        yield 'thiếu mốc đóng bán' => ['published', 'open', '-1 hour', null, '+2 hours', false];
        yield 'suất closed' => ['published', 'closed', '-1 hour', '+1 hour', '+2 hours', false];
        yield 'phim draft' => ['draft', 'open', '-1 hour', '+1 hour', '+2 hours', false];
    }

    #[DataProvider('bookableBoundaries')]
    public function testBookableShowtimeConditions(
        string $movieStatus,
        string $status,
        ?string $open,
        ?string $close,
        string $starts,
        bool $expected
    ): void {
        $slug = self::PREFIX . 'by-id';
        $this->createMovie($slug, $movieStatus, '2026-01-15');
        $id = $this->createShowtime($slug, $status, $open, $close, $starts);

        $row = $this->service->bookableShowtime($id, $this->asOf());

        $this->assertSame($expected, $row !== null);
        if ($row !== null) {
            // Trang sơ đồ ghế và `/checkout` đọc đúng các cột này; không lộ cột giữ ghế/đơn.
            $this->assertSame([
                'id', 'movie_title_snapshot', 'movie_title_en', 'starts_at', 'format', 'language',
                'duration_minutes_snapshot', 'room_code', 'room_name', 'cinema_name',
            ], array_keys($row));
            $this->assertSame($id, (int) $row['id']);
        }
    }

    public function testBookableShowtimeKeepsMicrosecondBoundary(): void
    {
        $slug = self::PREFIX . 'micro';
        $this->createMovie($slug, 'published', '2026-01-15');
        $id = $this->createShowtime($slug, 'open', '2026-06-01 12:00:00.000001', '+1 hour', '+2 hours');

        $this->assertNull($this->service->bookableShowtime($id, $this->asOf()));
        $this->assertNotNull($this->service->bookableShowtime(
            $id,
            new DateTimeImmutable('2026-06-01 19:00:00.000001', new DateTimeZone('Asia/Ho_Chi_Minh'))
        ));
    }

    public function testShowtimeSeatsOrderAndColumns(): void
    {
        $slug = self::PREFIX . 'seats';
        $this->createMovie($slug, 'published', '2026-01-15');
        $id = $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');
        $this->createShowtimeSeat($id, '2', 2, 'available');
        $this->createShowtimeSeat($id, '10', 1, 'blocked');
        $this->createShowtimeSeat($id, '2', 1, 'available');
        // Trùng nhãn và cột: thứ tự phụ phải là `seat_id`.
        $this->createShowtimeSeat($id, '2', 1, 'available', 'tie');
        // Suất khác không được lọt vào kết quả.
        $other = $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+3 days');
        $this->createShowtimeSeat($other, '1', 1, 'available', 'other');

        $rows = $this->service->showtimeSeats($id);

        $this->assertSame([
            'seat_id', 'seat_code_snapshot', 'row_label_snapshot', 'col_index_snapshot',
            'seat_type_snapshot', 'price_vnd', 'status', 'row_index_snapshot', 'expires_at',
        ], array_keys($rows[0]));
        // ORDER BY so chuỗi như SQL cũ: hàng '10' đứng trước '2'; consumer sắp lại tự nhiên.
        $this->assertSame(['101', '21', 'tie', '22'], array_column($rows, 'seat_code_snapshot'));
        $this->assertSame([75000, 'blocked', null], [$rows[0]['price_vnd'], $rows[0]['status'], $rows[0]['expires_at']]);
    }

    public function testSeatStatusInOtherCaseIsReturnedRaw(): void
    {
        $slug = self::PREFIX . 'case';
        $this->createMovie($slug, 'published', '2026-01-15');
        $id = $this->createShowtime($slug, 'open', '-1 hour', '+1 hour', '+2 hours');
        $this->createShowtimeSeat($id, 'A', 1, 'Blocked');

        $this->assertSame('Blocked', $this->service->showtimeSeats($id)[0]['status']);
    }

    public function testFindActiveOrderedExcludesInactiveAndSortsByName(): void
    {
        $this->createConcession('movietest-b', 'Bắp phô mai', 1);
        $this->createConcession('movietest-a', 'Ắp caramel', 1);
        $this->createConcession('movietest-c', 'Ngừng bán', 0);

        // Như ca gốc: DB verify không có món nền, nên đếm toàn bộ kết quả.
        $rows = $this->service->activeConcessions();

        $this->assertCount(2, $rows);
        $this->assertSame('Ắp caramel', $rows[0]['name']);
        $this->assertSame('Bắp phô mai', $rows[1]['name']);
        $this->assertSame(['id', 'sku', 'name', 'priceVnd', 'imagePath'], array_keys($rows[0]));
        $this->assertSame(20000, $rows[0]['priceVnd']);
        $this->assertNull($rows[0]['imagePath']);
    }

    // ==============================================================
    // Phim sắp chiếu và thể loại
    // ==============================================================

    public function testComingSoonListsFutureReleaseAndScheduledButNotOnSaleMovies(): void
    {
        $this->createMovie(self::PREFIX . 'soon-late', 'published', '2026-07-20');
        $this->createMovie(self::PREFIX . 'soon-early', 'published', '2026-06-10');
        // Ra mắt hôm qua nhưng đã có suất mở, cửa sổ bán mở sau AS_OF.
        $this->createMovie(self::PREFIX . 'soon-scheduled', 'published', '2026-05-31');
        $this->createShowtime(self::PREFIX . 'soon-scheduled', 'open', '+2 days', '+5 days', '+6 days');

        $this->assertSame(
            [self::PREFIX . 'soon-scheduled', self::PREFIX . 'soon-early', self::PREFIX . 'soon-late'],
            $this->comingSoonSlugs()
        );
    }

    public function testComingSoonExcludesOnSaleDraftAndPastMovies(): void
    {
        $this->createMovie(self::PREFIX . 'on-sale', 'published', '2026-07-01');
        $this->createShowtime(self::PREFIX . 'on-sale', 'open', '-1 hour', '+1 hour', '+2 hours');
        $this->createMovie(self::PREFIX . 'draft-soon', 'draft', '2026-07-01');
        $this->createMovie(self::PREFIX . 'past', 'published', '2026-05-01');
        $this->createMovie(self::PREFIX . 'today', 'published', '2026-06-01');
        $this->createMovie(self::PREFIX . 'no-date', 'published', null);
        // Suất đã hủy không làm phim thành sắp chiếu.
        $this->createMovie(self::PREFIX . 'cancelled-only', 'published', '2026-05-01');
        $this->createShowtime(self::PREFIX . 'cancelled-only', 'cancelled', '+2 days', '+5 days', '+6 days');

        $this->assertSame([], $this->comingSoonSlugs());
    }

    public function testGenreNamesByMovieGroupsNamesSortedByName(): void
    {
        $first = $this->createMovie(self::PREFIX . 'genre-a', 'published', '2026-01-15');
        $second = $this->createMovie(self::PREFIX . 'genre-b', 'published', '2026-01-15');
        $without = $this->createMovie(self::PREFIX . 'genre-none', 'published', '2026-01-15');
        $action = $this->createGenre('Hành động ' . $this->runSuffix);
        $comedy = $this->createGenre('Hài ' . $this->runSuffix);
        $this->linkGenre($first, $action);
        $this->linkGenre($first, $comedy);
        $this->linkGenre($second, $comedy);

        $names = $this->service->genreNamesByMovie([$first, $second, $without]);

        $this->assertSame([
            $first => ['Hài ' . $this->runSuffix, 'Hành động ' . $this->runSuffix],
            $second => ['Hài ' . $this->runSuffix],
        ], $names);
        $this->assertSame([], $this->service->genreNamesByMovie([]));
    }

    public function test_genre_names_in_english_fall_back_to_vietnamese(): void
    {
        $movie = $this->createMovie(self::PREFIX . 'genre-en', 'published', '2026-01-15');
        $action = $this->createGenre('Hành động ' . $this->runSuffix);
        $comedy = $this->createGenre('Hài ' . $this->runSuffix);
        $drama = $this->createGenre('Chính kịch ' . $this->runSuffix);
        $this->pdo->prepare('UPDATE genres SET name_en = ? WHERE id = ?')->execute(['Action ' . $this->runSuffix, $action]);
        $this->pdo->prepare('UPDATE genres SET name_en = ? WHERE id = ?')->execute(['  ', $drama]);
        foreach ([$action, $comedy, $drama] as $genre) {
            $this->linkGenre($movie, $genre);
        }

        $this->assertSame(
            [$movie => ['Action ' . $this->runSuffix, 'Chính kịch ' . $this->runSuffix, 'Hài ' . $this->runSuffix]],
            $this->service->genreNamesByMovie([$movie], 'en')
        );
        $this->assertSame(
            [$movie => ['Chính kịch ' . $this->runSuffix, 'Hài ' . $this->runSuffix, 'Hành động ' . $this->runSuffix]],
            $this->service->genreNamesByMovie([$movie], 'vi')
        );
    }

    // ==============================================================

    /** @return list<string> */
    private function comingSoonSlugs(): array
    {
        $slugs = [];
        foreach ($this->service->comingSoon($this->asOf(), '2026-06-01') as $row) {
            if (str_starts_with((string) $row['slug'], self::PREFIX)) {
                $slugs[] = (string) $row['slug'];
            }
        }

        return $slugs;
    }

    private function createGenre(string $name): int
    {
        $this->pdo->prepare(
            'INSERT INTO genres (name, created_at, updated_at) VALUES (?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$name]);

        return (int) $this->pdo->lastInsertId();
    }

    private function linkGenre(int $movieId, int $genreId): void
    {
        $this->pdo->prepare(
            'INSERT INTO movie_genres (movie_id, genre_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))'
        )->execute([$movieId, $genreId]);
    }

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

        return $this->service->bookableShowtimesOfMovie($movieId, $this->asOf());
    }

    /**
     * Chỉ giữ các dòng thuộc fixture của test này, theo đúng thứ tự trả về.
     *
     * @return list<string>
     */
    private function foundSlugs(): array
    {
        $slugs = [];
        foreach ($this->service->nowShowing($this->asOf()) as $row) {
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
        foreach ($this->service->nowShowing($this->asOf()) as $row) {
            if (str_starts_with((string) $row['slug'], self::PREFIX)) {
                $ids[] = (int) $row['id'];
            }
        }
        return $ids;
    }

    private function createCinema(): int
    {
        $code = 'MOVIETEST-' . $this->runSuffix;
        $stmt = $this->pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $stmt->execute([$code, 'Movie Test Cinema', 'Test', 'Asia/Ho_Chi_Minh']);
        return (int) $this->pdo->lastInsertId();
    }

    private function createRoom(): int
    {
        $code = 'MR' . $this->runSuffix;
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

    private function createShowtimeSeat(
        int $showtimeId,
        string $rowLabel,
        int $col,
        string $status,
        ?string $code = null
    ): void {
        $code ??= $rowLabel . $col;
        $this->pdo->prepare(
            'INSERT INTO seat_types (code, name, created_at, updated_at)
             VALUES (?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        )->execute(['mt-' . $this->runSuffix, 'Movie Test Seat']);
        $typeId = (int) $this->pdo->lastInsertId();
        // Mỗi ghế một hàng vật lý riêng trong phòng fixture để không đụng khóa duy nhất.
        $index = (int) $this->pdo->query('SELECT COUNT(*) FROM seats WHERE room_id = ' . $this->roomId)->fetchColumn() + 1;
        $this->pdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$this->roomId, $typeId, $code, $rowLabel, $index, $col]);
        $seatId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id, seat_code_snapshot,
                                         row_label_snapshot, col_index_snapshot, row_index_snapshot,
                                         seat_type_snapshot, price_vnd, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Thường', 75000, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([$showtimeId, $seatId, $this->roomId, $typeId, $code, $rowLabel, $col, $index, $status]);
    }

    private function createConcession(string $sku, string $name, int $active): void
    {
        $this->pdo->prepare(
            'INSERT INTO concessions (sku, name, price_vnd, is_active, created_at, updated_at)
             VALUES (?, ?, 20000, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$sku, $name, $active]);
    }
}
