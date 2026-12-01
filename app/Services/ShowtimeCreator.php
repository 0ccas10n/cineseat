<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use PDO;
use Throwable;

/**
 * ShowtimeCreator — tạo suất chiếu ở trạng thái `draft`.
 *
 * Đây là NỬA ĐẦU của cặp tạo/công bố, tách bạch với `ShowtimePublisher`:
 * creator ghi MỘT dòng `showtimes` (kèm snapshot phim + mốc chiếm phòng), không
 * đụng `showtime_seats`; publisher sau đó mới sinh inventory và chuyển `open`.
 * `createDraft()` **commit xong trả về** rồi caller mới gọi `publish()` — không
 * gọi publisher bên trong transaction này (publisher từ chối chạy khi connection
 * đang có transaction, xem `PublishException::CALLER_TRANSACTION`).
 *
 * Hợp đồng tách hai bước là CÓ CHỦ ĐÍCH, không phải sơ suất: nếu `createDraft()`
 * thành công mà `publish()` sau đó hỏng (thiếu giá, layout hỏng…), thì draft
 * vẫn còn nguyên và publish lại được. Ngược lại gộp chung một transaction thì
 * lỗi publish sẽ xoá luôn suất vừa tạo, và lỗi ở `COMMIT` sẽ khiến không biết
 * mình đã có suất hay chưa. Không hứa rollback chung hai lời gọi.
 *
 * Quy ước timezone: mọi `DateTimeImmutable` đầu vào được chuẩn hoá sang UTC
 * trước khi bind. KHÔNG suy diễn từ `date_default_timezone_get()` và không đổi
 * timezone toàn cục; caller truyền mốc theo đúng ý nghĩa thời gian của mình.
 *
 * Chạy trên connection Laravel được tiêm (P6 T8); SQL ở `ShowtimeQueries`, transaction ở
 * `OwnedTransaction` (READ COMMITTED, lỗi nào cũng trả connection về level 0).
 */
final class ShowtimeCreator
{
    /** Format bind cho cột DATETIME(6) — giữ microsecond. */
    private const SQL_DATETIME = 'Y-m-d H:i:s.u';

    /** Độ dài cột `movie_title_snapshot`; title phim dài hơn ⇒ từ chối, không cắt. */
    private const MAX_TITLE_LENGTH = 200;

    /** Độ dài cột `format` / `language`. */
    private const MAX_FORMAT_LENGTH = 20;
    private const MAX_LANGUAGE_LENGTH = 20;

    /**
     * Trần của `cleanup_minutes`, theo đúng miền cột `SMALLINT UNSIGNED`
     * (65535). Service nói trước cột, để lỗi là lỗi nghiệp vụ có `reason`
     * thay vì `PDOException` tràn ra từ `STRICT_TRANS_TABLES`.
     */
    private const MAX_CLEANUP_MINUTES = 65535;

    /** Trần của `duration_minutes_snapshot`, cùng lý do trên. */
    private const MAX_DURATION_MINUTES = 65535;

    private readonly ShowtimeQueries $queries;

    public function __construct(private readonly Connection $connection)
    {
        $this->queries = new ShowtimeQueries($connection);
    }

    /**
     * Tạo một suất `draft`, trả `showtimes.id`.
     *
     * @param int                  $movieId        Phim nguồn, phải `published`.
     * @param int                  $roomId         Phòng chiếu, phải active và rạp active.
     * @param DateTimeImmutable    $startsAt       Giờ bắt đầu, phải > đồng hồ DB.
     * @param DateTimeImmutable    $salesOpenAt    Mở cửa sổ bán. BẮT BUỘC tường minh —
     *                                           không âm thầm đặt hộ.
     * @param DateTimeImmutable    $salesCloseAt   Đóng cửa sổ bán, phải ≤ `startsAt`.
     * @param string               $format         Lưu đúng chuỗi caller truyền (không trim/uppercase).
     * @param string               $language       Lưu đúng chuỗi caller truyền.
     * @param int                  $cleanupMinutes Giờ dọn phòng, ≥ 0.
     *
     * @throws CreateShowtimeException Nghiệp vụ từ chối (xem hằng `reason`).
     *                                  `COMMIT_OUTCOME_UNKNOWN` nghĩa là CHƯA BIẾT
     *                                  draft đã được ghi hay chưa — không phải "chưa có".
     * @throws PDOException           Lỗi storage, re-emit nguyên vẹn.
     */
    public function createDraft(
        int $movieId,
        int $roomId,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $salesOpenAt,
        DateTimeImmutable $salesCloseAt,
        string $format,
        string $language,
        int $cleanupMinutes
    ): int {
        // (a) Input sai chặn TRƯỚC mọi SQL — không mở transaction cho lời gọi
        //     chắc chắn sai. `movieId`/`roomId` chỉ cần > 0, phần tồn tại để
        //     transaction dưới khóa quyết định.
        $this->assertPositiveIds($movieId, $roomId);
        $this->assertFormatAndLanguage($format, $language);
        $this->assertCleanupMinutes($cleanupMinutes);

        // (b) Từ chối transaction của CALLER trước mọi SQL. Creator sở hữu
        //     transaction nên nếu caller đang giữ, mọi DML sẽ nằm trong
        //     transaction của họ và rollback của ta sẽ xoá cả việc của họ.
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::CALLER_TRANSACTION,
                'ShowtimeCreator sở hữu transaction nên không chạy được trong transaction của caller.',
                ['movie_id' => $movieId, 'room_id' => $roomId]
            );
        }

        // Chuẩn hoá UTC + giữ microsecond MỘT lần, dùng lại cho cả insert và
        // mọi so sánh. Nhờ vậy công thức được tính trên đúng giá trị sẽ ghi.
        $startsAtUtc = $this->toUtc($startsAt);
        $salesOpenUtc = $this->toUtc($salesOpenAt);
        $salesCloseUtc = $this->toUtc($salesCloseAt);

        // (c) READ COMMITTED cho riêng transaction này (`SET TRANSACTION` ngay trước BEGIN, trên đúng
        //     PDO mở transaction). Lỗi BEGIN đi ra nguyên trạng như bản PDO cũ.
        $pdo = $this->begin($movieId, $roomId);

        $opened = true;
        try {

            // (d) KHÓA PHÒNG TRƯỚC mọi thứ khác — phòng là mutex xếp lịch
            //     (docs/database-design.md mục 6). Tuần tự hoá việc kiểm tra
            //     overlap + chèn, nên hai creator cùng phòng không thể cùng
            //     thấy "phòng trống".
            $room = $this->queries->lockRoom($roomId);

            if ($room === null) {
                throw CreateShowtimeException::of(
                    CreateShowtimeException::ROOM_NOT_FOUND,
                    "Phòng {$roomId} không tồn tại.",
                    ['room_id' => $roomId]
                );
            }

            // (e) Đọc cinema bằng truy vấn rõ ràng, KHÔNG JOIN và KHÔNG
            //     `FOR UPDATE`: ngoài phòng chỉ khóa chia sẻ dòng phim ở (f), giữ
            //     thứ tự room → movie như Publisher, tránh mở đường deadlock với
            //     writer đi theo thứ tự khác. Rạp KHÔNG đổi giữa lúc ta đọc và
            //     lúc commit — đây là giới hạn đã biết, xem docblock cuối file.
            $cinema = $this->readCinema((int) $room['cinema_id']);
            $this->assertCinemaActive($cinema, $roomId);

            if ((int) $room['is_active'] !== 1) {
                throw CreateShowtimeException::of(
                    CreateShowtimeException::ROOM_INACTIVE,
                    "Phòng {$roomId} đang inactive ⇒ không tạo suất trong phòng này.",
                    ['room_id' => $roomId]
                );
            }

            // (f) ĐỌC PHIM MỘT LẦN, dùng chính dữ liệu đó cho MỌI quyết định:
            //     kiểm tra published, kiểm tra duration, chụp title, chụp
            //     duration. Khóa `FOR SHARE` (sau phòng, thứ tự room → movie)
            //     giữ tới commit: archive/sửa phim cần `FOR UPDATE` nên không
            //     thể đổi status giữa lúc kiểm `published` và lúc INSERT suất.
            $movie = $this->queries->lockMovieForSnapshot($movieId);
            $this->assertMoviePublished($movie, $movieId);

            $durationMinutes = (int) $movie['duration_minutes'];
            $this->assertDurationSnapshot($durationMinutes, $movieId);

            // `movies.title` là VARCHAR(255) nhưng `movie_title_snapshot` là
            // VARCHAR(200) ⇒ tên phim dài hơn 200 ký tự sẽ bị cắt câm dưới
            // `STRICT_TRANS_TABLES`. KHÔNG tự cắt: snapshot cắt là snapshot sai,
            // và suất sẽ hiện tên khác với phim vĩnh viễn.
            $title = (string) $movie['title'];
            $titleLength = mb_strlen($title);

            if ($titleLength > self::MAX_TITLE_LENGTH) {
                throw CreateShowtimeException::of(
                    CreateShowtimeException::INVALID_INPUT,
                    "Tên phim {$movieId} dài {$titleLength} ký tự, vượt cột "
                    . 'movie_title_snapshot VARCHAR(' . self::MAX_TITLE_LENGTH . ') — không tạo snapshot cắt câm.',
                    [
                        'movie_id' => $movieId,
                        'title_length' => $titleLength,
                        'max' => self::MAX_TITLE_LENGTH,
                    ]
                );
            }

            // (g) Tính mốc chiếm phòng TỪ SNAPSHOT, không từ runtime metadata:
            //     `ends_at = starts_at + duration_minutes_snapshot`, rồi
            //     `occupied_until = ends_at + cleanup_minutes`.
            $endsAtUtc = $startsAtUtc->modify("+{$durationMinutes} minutes");
            $occupiedUntilUtc = $endsAtUtc->modify("+{$cleanupMinutes} minutes");

            $this->assertOccupiedWindow(
                $startsAtUtc,
                $endsAtUtc,
                $occupiedUntilUtc,
                $salesOpenUtc,
                $salesCloseUtc
            );

            // (h) `startsAt > DB now`, đọc bằng statement MỚI sau khi đã có
            //     khóa — không dùng mốc lấy trước lúc chờ khóa
            //     (docs/database-design.md mục 6).
            $this->assertStartsInFuture($startsAtUtc);

            // (i) Overlap: DÙNG LẠI đúng query của publisher
            //     (`ShowtimeQueries::findOverlapping`) với `$showtimeId = 0` — suất mới
            //     chưa có id nên không có dòng nào để loại trừ. Công thức nửa
            //     mở và mọi status trừ `cancelled` nằm trong query đó, KHÔNG
            //     nhân bản thêm ở đây.
            $conflicts = $this->queries->findOverlapping(
                0,
                $roomId,
                $occupiedUntilUtc->format(self::SQL_DATETIME),
                $startsAtUtc->format(self::SQL_DATETIME)
            );

            if ($conflicts !== []) {
                $ids = array_map(static fn (array $c): int => (int) $c['id'], $conflicts);
                $first = $conflicts[0];

                throw CreateShowtimeException::of(
                    CreateShowtimeException::ROOM_BUSY,
                    "Phòng {$roomId} đang bận: suất mới trùng với suất "
                    . implode(', ', $ids) . '.',
                    [
                        'movie_id' => $movieId,
                        'room_id' => $roomId,
                        'starts_at' => $startsAtUtc->format(self::SQL_DATETIME),
                        'occupied_until' => $occupiedUntilUtc->format(self::SQL_DATETIME),
                        'conflicting_showtime_ids' => $ids,
                        'first_conflict' => [
                            'id' => (int) $first['id'],
                            'status' => (string) $first['status'],
                            'starts_at' => (string) $first['starts_at'],
                            'occupied_until' => (string) $first['occupied_until'],
                        ],
                    ]
                );
            }

            // (j) INSERT. Không ghi `showtime_seats`: creator chỉ tạo suất,
            //     inventory là việc của publisher ở lời gọi kế tiếp.
            $showtimeId = $this->queries->insertDraft([
                'movie_id' => $movieId,
                'room_id' => $roomId,
                'starts_at' => $startsAtUtc->format(self::SQL_DATETIME),
                'ends_at' => $endsAtUtc->format(self::SQL_DATETIME),
                'occupied_until' => $occupiedUntilUtc->format(self::SQL_DATETIME),
                'sales_open_at' => $salesOpenUtc->format(self::SQL_DATETIME),
                'sales_close_at' => $salesCloseUtc->format(self::SQL_DATETIME),
                // Snapshot điểm thời gian: sửa title/duration của phim sau đây
                // KHÔNG đổi hai cột này, và publisher không tính lại.
                'movie_title_snapshot' => $title,
                'duration_minutes_snapshot' => $durationMinutes,
                'cleanup_minutes' => $cleanupMinutes,
                'layout_version' => (int) $room['layout_version'],
                'format' => $format,
                'language' => $language,
            ]);

            $opened = false;
            $this->commitOrReportUnknown($pdo, $movieId, $roomId, $showtimeId);

            return $showtimeId;
        } catch (Throwable $e) {
            // Chỉ rollback transaction MÌNH ĐÃ MỞ và còn active. Transaction
            // của caller đã bị từ chối ở (b) nên không có khả năng này.
            if ($opened) {
                $this->rollback($pdo, $e, $roomId);
            }

            throw $e;
        }
    }

    // ==============================================================
    // Validate — input
    // ==============================================================

    private function assertPositiveIds(int $movieId, int $roomId): void
    {
        if ($movieId <= 0) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_INPUT,
                "movieId phải là số nguyên dương; nhận {$movieId}.",
                ['movie_id' => $movieId, 'room_id' => $roomId]
            );
        }

        if ($roomId <= 0) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_INPUT,
                "roomId phải là số nguyên dương; nhận {$roomId}.",
                ['movie_id' => $movieId, 'room_id' => $roomId]
            );
        }
    }

    /**
     * `format`/`language` là chuỗi tự do, chỉ bị chặn bởi miền cột thật
     * (`VARCHAR(20)`).
     *
     * KHÔNG đặt allowlist kiểu `2D`/`3D`/`vi`: schema KHÔNG có CHECK nào cho
     * hai cột này và dữ liệu thật (`price_rules.format`) đã có nhiều giá trị —
     * bịa thêm allowlist ở đây sẽ chặn những format người dùng đã định giá.
     * Đồng thời KHÔNG âm thầm lấy DEFAULT của cột: giá trị rỗng vẫn phải được
     * từ chối, vì đó là lỗi input chứ không phải lựa chọn hợp lệ.
     */
    private function assertFormatAndLanguage(string $format, string $language): void
    {
        $this->assertColumnFits('format', $format, self::MAX_FORMAT_LENGTH);
        $this->assertColumnFits('language', $language, self::MAX_LANGUAGE_LENGTH);
    }

    private function assertColumnFits(string $column, string $value, int $max): void
    {
        $length = mb_strlen($value);

        if ($length === 0) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_INPUT,
                "{$column} không được rỗng.",
                ['column' => $column]
            );
        }

        if ($length > $max) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_INPUT,
                "{$column} dài {$length} ký tự, vượt giới hạn cột VARCHAR({$max}).",
                ['column' => $column, 'length' => $length, 'max' => $max]
            );
        }
    }

    private function assertCleanupMinutes(int $cleanupMinutes): void
    {
        // `cleanup_minutes >= 0` là CHECK của cột, nhưng số âm sẽ bị
        // `SMALLINT UNSIGNED` reject ở tầng driver ⇒ nói trước để lỗi có reason.
        if ($cleanupMinutes < 0) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_INPUT,
                "cleanupMinutes phải >= 0; nhận {$cleanupMinutes}.",
                ['cleanup_minutes' => $cleanupMinutes]
            );
        }

        if ($cleanupMinutes > self::MAX_CLEANUP_MINUTES) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_INPUT,
                "cleanupMinutes = {$cleanupMinutes} vượt miền cột SMALLINT UNSIGNED.",
                ['cleanup_minutes' => $cleanupMinutes, 'max' => self::MAX_CLEANUP_MINUTES]
            );
        }
    }

    // ==============================================================
    // Validate — nguồn
    // ==============================================================

    /**
     * Đọc rạp: truy vấn rõ ràng, không khóa.
     *
     * @return array{id:int,timezone:string,is_active:int}|null
     */
    private function readCinema(int $cinemaId): ?array
    {
        $row = $this->queries->findCinema($cinemaId);

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'timezone' => (string) $row['timezone'],
            'is_active' => (int) $row['is_active'],
        ];
    }

    /** @param array{id:int,timezone:string,is_active:int}|null $cinema */
    private function assertCinemaActive(?array $cinema, int $roomId): void
    {
        // FK RESTRICT từ `rooms` bảo đảm rạp tồn tại, nên `null` là trường hợp
        // không thể xảy ra — kiểm vẫn giữ nguyên để không dựa vào điều đó.
        if ($cinema === null) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::CINEMA_INACTIVE,
                "Rạp của phòng {$roomId} không tồn tại.",
                ['room_id' => $roomId]
            );
        }

        if ($cinema['is_active'] !== 1) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::CINEMA_INACTIVE,
                "Rạp {$cinema['id']} đang inactive ⇒ không tạo suất trong phòng {$roomId}.",
                ['room_id' => $roomId, 'cinema_id' => $cinema['id']]
            );
        }
    }

    /** @param array<string,mixed>|null $movie */
    private function assertMoviePublished(?array $movie, int $movieId): void
    {
        if ($movie === null) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::MOVIE_NOT_FOUND,
                "Phim {$movieId} không tồn tại.",
                ['movie_id' => $movieId]
            );
        }

        $status = (string) $movie['status'];

        if ($status !== 'published') {
            throw CreateShowtimeException::of(
                CreateShowtimeException::MOVIE_NOT_PUBLISHED,
                "Phim {$movieId} có status '{$status}', không phải published ⇒ không tạo suất được.",
                ['movie_id' => $movieId, 'status' => $status]
            );
        }
    }

    private function assertDurationSnapshot(int $durationMinutes, int $movieId): void
    {
        // `ck_movies_duration` chặn <= 0 và `ck_showtimes_duration_pos` chặn
        // <= 0, nên giá trị này lẽ ra không tồn tại. Nhưng nếu có, ta KHÔNG đoán
        // duration thay phim — suất sẽ mang snapshot sai và lịch sai vĩnh viễn.
        if ($durationMinutes <= 0) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_DURATION,
                "Phim {$movieId} có duration_minutes = {$durationMinutes} không dùng được làm snapshot.",
                ['movie_id' => $movieId, 'duration_minutes' => $durationMinutes]
            );
        }

        if ($durationMinutes > self::MAX_DURATION_MINUTES) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_DURATION,
                "Phim {$movieId} có duration_minutes = {$durationMinutes} vượt miền cột "
                . 'SMALLINT UNSIGNED của snapshot.',
                [
                    'movie_id' => $movieId,
                    'duration_minutes' => $durationMinutes,
                    'max' => self::MAX_DURATION_MINUTES,
                ]
            );
        }
    }

    // ==============================================================
    // Validate — lịch
    // ==============================================================

    /**
     * `startsAt < endsAt <= occupiedUntil` và
     * `salesOpenAt < salesCloseAt <= startsAt`.
     *
     * So sánh trên `DateTimeImmutable` ⇒ đúng cả ở ranh giới microsecond, và
     * đúng cả khi `ends_at`/mốc khác rơi qua nửa đêm (DateTimeImmutable tự
     * cuộn ngày, không cộng tay ra chuỗi).
     */
    private function assertOccupiedWindow(
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
        DateTimeImmutable $occupiedUntil,
        DateTimeImmutable $salesOpenAt,
        DateTimeImmutable $salesCloseAt
    ): void {
        if (!($startsAt < $endsAt)) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_TIME_WINDOW,
                'starts_at >= ends_at — suất có thời lượng không hợp lệ.',
                [
                    'starts_at' => $startsAt->format(self::SQL_DATETIME),
                    'ends_at' => $endsAt->format(self::SQL_DATETIME),
                ]
            );
        }

        if (!($endsAt <= $occupiedUntil)) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_TIME_WINDOW,
                'ends_at > occupied_until.',
                [
                    'ends_at' => $endsAt->format(self::SQL_DATETIME),
                    'occupied_until' => $occupiedUntil->format(self::SQL_DATETIME),
                ]
            );
        }

        if (!($salesOpenAt < $salesCloseAt)) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_TIME_WINDOW,
                'sales_open_at >= sales_close_at.',
                [
                    'sales_open_at' => $salesOpenAt->format(self::SQL_DATETIME),
                    'sales_close_at' => $salesCloseAt->format(self::SQL_DATETIME),
                ]
            );
        }

        if (!($salesCloseAt <= $startsAt)) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::INVALID_TIME_WINDOW,
                'sales_close_at > starts_at — cửa sổ bán mở sau khi suất đã bắt đầu.',
                [
                    'sales_close_at' => $salesCloseAt->format(self::SQL_DATETIME),
                    'starts_at' => $startsAt->format(self::SQL_DATETIME),
                ]
            );
        }
    }

    private function assertStartsInFuture(DateTimeImmutable $startsAt): void
    {
        $nowUtc = new DateTimeImmutable($this->queries->dbNow(), new DateTimeZone('UTC'));

        if (!($nowUtc < $startsAt)) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::STARTS_IN_PAST,
                'starts_at <= DB now — không tạo suất đã bắt đầu.',
                [
                    'starts_at' => $startsAt->format(self::SQL_DATETIME),
                    'db_now' => $nowUtc->format(self::SQL_DATETIME),
                ]
            );
        }
    }

    // ==============================================================
    // Commit / rollback
    // ==============================================================

    /**
     * Mở transaction. Lỗi BEGIN đi ra nguyên trạng (bản PDO cũ không bọc reason); BEGIN lỡ mở rồi
     * không rollback được ⇒ cùng nhãn "không biết trạng thái cuối" như `rollback()`.
     */
    private function begin(int $movieId, int $roomId): PDO
    {
        try {
            return OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN,
                'Rollback thất bại: trạng thái transaction không còn xác định. '
                . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.',
                [
                    'movie_id' => $movieId,
                    'room_id' => $roomId,
                    'rollback_error' => $cleanup->getPrevious()?->getMessage(),
                ],
                $cleanup->getPrevious(),
                $cleanup->original
            );
        }
    }

    private function toUtc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Commit, và nếu commit lỗi thì báo `COMMIT_OUTCOME_UNKNOWN`.
     *
     * Lỗi commit KHÔNG cho biết server đã nhận và ghi WAL hay chưa: có thể đã
     * ghi xong rồi mất xác nhận qua mạng (⇒ draft ĐÃ có), hoặc chưa nhận gì
     * (⇒ chưa có). Báo lỗi thường sẽ khiến caller hiểu là "chắc chắn chưa tạo"
     * rồi thử lại — lúc đó có thể sinh hai draft. Vì vậy phải báo rõ là CHƯA BIẾT.
     *
     * KHÔNG retry: retry commit là đoán.
     *
     * `$showtimeId` là id `lastInsertId()` ĐÃ CÓ trước khi commit, nên gửi kèm
     * để caller có một dữ liệu đối chiếu: nó biết chính xác id mà nếu commit
     * thật thành công thì dòng sẽ mang. Đây KHÔNG phải khẳng định "draft đã
     * tồn tại" — trạng thái vẫn chưa biết — mà là chìa khoá để caller tra
     * lại bằng connection KHÁC thay vì gọi `createDraft()` lại mù quáng.
     */
    private function commitOrReportUnknown(PDO $pdo, int $movieId, int $roomId, int $showtimeId): void
    {
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $commitFailure) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN,
                'Commit transaction tạo suất không xác nhận được: chưa biết draft đã được ghi hay chưa. '
                . 'KHÔNG retry, KHÔNG dùng lại connection này để phân giải.',
                [
                    'movie_id' => $movieId,
                    'room_id' => $roomId,
                    'showtime_id' => $showtimeId,
                    'commit_error' => $commitFailure->getMessage(),
                ],
                $commitFailure
            );
        }
    }

    /**
     * Rollback transaction của creator.
     *
     * Rollback hỏng KHÁC hẳn lỗi trước commit: không có gì được bảo đảm, và ném
     * lại `$original` là mất thông tin đó. Báo riêng `COMMIT_OUTCOME_UNKNOWN`
     * (nhãn dùng chung cho "không biết trạng thái cuối"), nối `$original` làm
     * previous. Không retry, không khuyên dùng lại connection đã hỏng.
     */
    private function rollback(PDO $pdo, Throwable $original, int $roomId): void
    {
        try {
            // DB đã tự rollback (vd deadlock) ⇒ chỉ bỏ connection, lỗi gốc đi tiếp.
            OwnedTransaction::rollBack($this->connection, $pdo);
        } catch (Throwable $rollbackFailure) {
            throw CreateShowtimeException::of(
                CreateShowtimeException::COMMIT_OUTCOME_UNKNOWN,
                'Rollback thất bại: trạng thái transaction không còn xác định. '
                . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.',
                [
                    'room_id' => $roomId,
                    'rollback_error' => $rollbackFailure->getMessage(),
                ],
                $rollbackFailure,
                $original
            );
        }
    }
}