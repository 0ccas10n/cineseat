<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use App\Legacy\Models\PriceRule;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * ShowtimePublisher — công bố một suất chiếu: tạo inventory `showtime_seats`
 * rồi chuyển `draft` → `open`, tất cả trong MỘT transaction mà service này
 * sở hữu.
 *
 * Hợp đồng state (đã chốt, xem `docs/database-design.md` mục A):
 * - `draft` + inventory = 0  → tạo mới (`created`).
 * - `draft` + inventory > 0  → **từ chối** `INCONSISTENT_STATE`. Lần publish
 *   trước đã chết sau khi insert ⇒ không tự sửa, không xoá dòng cũ.
 * - `open`  + inventory > 0  → `already_open`, KHÔNG ghi thêm dòng nào.
 *   Chỉ bảo đảm "đang open và có ≥1 dòng inventory"; KHÔNG bảo đảm inventory
 *   đầy đủ và KHÔNG so với layout vật lý hiện tại.
 * - `open`  + inventory = 0  → **từ chối** `INCONSISTENT_STATE`.
 * - `closed` / `completed` / `cancelled` → **từ chối** `INCONSISTENT_STATE`.
 *
 * Replay phải PHÂN NHÁNH TRƯỚC mọi validation dành cho tạo mới. Nghĩa là:
 * phim đã `archived`, rạp/phòng `inactive`, suất đã bắt đầu, giá đã đổi hay
 * layout đã đổi đều KHÔNG làm replay thất bại — vì lần đầu đã chốt những
 * thứ đó rồi, và inventory đã tồn tại là chân lý. Ngược lại, nếu validate
 * nguồn trước, một lần publish lại sau khi phim bị archive sẽ hỏng suất đang
 * bán.
 *
 * Snapshot phim (`movie_title_snapshot`, `duration_minutes_snapshot`) đã được
 * ghi lúc TẠO suất — publisher KHÔNG tính lại từ `movies.duration_minutes`
 * hiện tại, và cũng không sửa hai cột đó. Tính lại sẽ phá đúng tính chất
 * snapshot mà bán vé dựa vào.
 *
 * Ranh giới mức bảo đảm (không nói quá):
 * - Mỗi tập nguồn (`rooms`, `showtimes`, `seats`, `cinemas`, `movies`,
 *   `price_rules`) được đọc **đúng một lần** và dùng lại. Dưới READ COMMITTED
 *   mỗi statement có read view riêng ⇒ các tập KHÔNG phải một snapshot
 *   chung; writer không tuân thủ protocol vẫn có thể đổi nguồn giữa các
 *   statement.
 * - Giá: `PriceRuleService::resolveForSeatTypes()` dùng chung read view của
 *   MỘT statement đọc `price_rules` cho mọi loại ghế. KHÔNG `FOR UPDATE`
 *   `price_rules`, không đổi isolation toàn hệ thống.
 * - Tuần tự hoá phòng đến từ khóa X-lock trên `rooms` trong protocol này, KHÔNG
 *   phải từ constraint của DB: writer không khóa phòng vẫn có thể chen suất
 *   trùng. Publisher không đặt quy định cho writer khác.
 *
 * Chạy trên connection Laravel được tiêm (P6 T9): SQL ở `ShowtimeQueries`, transaction ở
 * `OwnedTransaction` (READ COMMITTED trên đúng PDO, lỗi nào cũng trả connection về level 0).
 */
final class ShowtimePublisher
{
    /** Trạng thái suất mà lần publish này tạo ra. */
    public const CREATED = 'created';
    public const ALREADY_OPEN = 'already_open';

    /** Trạng thái ban đầu của ghế đưa vào tồn bán. */
    private const SEAT_AVAILABLE = 'available';

    /** Ghế `is_active = 0`: có mặt trong inventory nhưng không bán được. */
    private const SEAT_BLOCKED = 'blocked';

    /** Format bind cho cột DATETIME(6) — mọi mốc đọc từ DB là UTC. */
    private const SQL_DATETIME = 'Y-m-d H:i:s.u';

    /** Ràng buộc consumer: mọi ghế phải có snapshot vị trí hàng hợp lệ. */
    private const MAX_ROW_INDEX = 65535;

    private readonly ShowtimeQueries $queries;

    /**
     * @param ?PriceRuleService $pricing Điểm tiêm cho test. Mặc định dựng mới ở mỗi lần publish trên
     *                                   ĐÚNG PDO của transaction publish (C7), vì giá phải đọc trong
     *                                   transaction đó.
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ?PriceRuleService $pricing = null
    ) {
        $this->queries = new ShowtimeQueries($connection);
    }

    /**
     * Công bố suất `$showtimeId`.
     *
     * @return array{outcome: string, showtimeId: int, totalSeats: int}
     *
     * @throws PublishException            Lý do nghiệp vụ đã chốt (xem hằng).
     * @throws IndeterminatePriceException Giá không xác định — re-emit nguyên,
     *                                     kèm `reason()` gốc (MISSING/TIE/BROKEN_RULE).
     * @throws PDOException                Lỗi storage, re-emit nguyên.
     */
    public function publish(int $showtimeId): array
    {
        if ($showtimeId <= 0) {
            throw new InvalidArgumentException('showtimeId phải là số nguyên dương.');
        }

        // (a) Kiểm tra transaction của CALLER TRƯỚC mọi SQL. Publisher cần
        //     transaction sạch: nếu caller đang giữ, mọi DML sẽ nằm trong
        //     transaction của họ và rollback của publisher sẽ xoá cả việc họ.
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PublishException::of(
                PublishException::CALLER_TRANSACTION,
                'ShowtimePublisher sở hữu transaction nên không chạy được trong transaction của caller.',
                ['showtime_id' => $showtimeId]
            );
        }

        // (b) Pre-read NGOÀI transaction để tìm roomId và xử lý not_found —
        //     không mở transaction cho một suất không tồn tại.
        $pre = $this->queries->findRoomId($showtimeId);
        if ($pre === null) {
            throw PublishException::of(
                PublishException::NOT_FOUND,
                "Suất chiếu {$showtimeId} không tồn tại.",
                ['showtime_id' => $showtimeId]
            );
        }
        $initialRoomId = (int) $pre['room_id'];

        // (c) READ COMMITTED cho riêng transaction này, trên đúng PDO mở transaction. Lỗi BEGIN đi ra
        //     nguyên trạng như bản PDO cũ.
        $pdo = $this->begin($showtimeId);

        $opened = true;
        try {

            // (d) Khóa phòng và khóa suất bằng HAI truy vấn riêng, đúng thứ tự
            //     chuẩn room → showtime. Không JOIN khóa thêm bảng nào.
            $room = $this->queries->lockRoom($initialRoomId);
            $showtime = $this->queries->lockShowtime($showtimeId);

            if ($showtime === null) {
                // Bị xoá giữa pre-read và lúc khóa (FK RESTRICt thực tế chặn
                // xoá khi đã có inventory, nhưng draft rỗng thì xoá được).
                throw PublishException::of(
                    PublishException::NOT_FOUND,
                    "Suất chiếu {$showtimeId} không còn tồn tại khi đã khóa.",
                    ['showtime_id' => $showtimeId]
                );
            }

            // (e) Đọc lại roomId SAU khi khóa. Nếu khác, tiếp tục dưới khóa
            //     phòng cũ sẽ tạo inventory sai phòng ⇒ từ chối ngay.
            if ($room === null || (int) $showtime['room_id'] !== $initialRoomId) {
                throw PublishException::of(
                    PublishException::ROOM_CHANGED,
                    "Suất {$showtimeId} đã đổi phòng (khóa phòng {$initialRoomId}, "
                    . 'dưới khóa là phòng ' . (int) $showtime['room_id']
                    . '). Không tiếp tục dưới khóa phòng cũ.',
                    [
                        'showtime_id' => $showtimeId,
                        'locked_room_id' => $initialRoomId,
                        'current_room_id' => (int) $showtime['room_id'],
                    ]
                );
            }

            // (f) PHÂN NHÁNH REPLAY/STATE trước mọi validation dành cho tạo mới.
            $inventoryCount = $this->queries->countInventory($showtimeId);
            $status = (string) $showtime['status'];

            if ($status === self::openStatus()) {
                if ($inventoryCount > 0) {
                    // Commit một transaction rỗng: chỉ để giải phóng khóa đúng
                    // cách. KHÔNG phải "commit một phần" — không có DML nào.
                    $opened = false;
                    $this->commitOrReportUnknown($pdo, $showtimeId, false);

                    return [
                        'outcome' => self::ALREADY_OPEN,
                        'showtimeId' => $showtimeId,
                        'totalSeats' => $inventoryCount,
                    ];
                }

                throw PublishException::of(
                    PublishException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} đang open nhưng không có dòng inventory nào.",
                    ['showtime_id' => $showtimeId, 'status' => $status, 'inventory' => 0]
                );
            }

            if ($status !== self::draftStatus()) {
                throw PublishException::of(
                    PublishException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} có status '{$status}', không phải draft ⇒ không công bố được.",
                    ['showtime_id' => $showtimeId, 'status' => $status, 'inventory' => $inventoryCount]
                );
            }

            if ($inventoryCount > 0) {
                throw PublishException::of(
                    PublishException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} đang draft nhưng đã có {$inventoryCount} dòng inventory "
                    . '— lần publish trước không hoàn tất. Publisher KHÔNG tự sửa dữ liệu này.',
                    ['showtime_id' => $showtimeId, 'status' => $status, 'inventory' => $inventoryCount]
                );
            }

            // ---- Từ đây là validation + ghi dành cho tạo MỚI ---------------

            $rows = $this->validateSchedule($showtime, $room, $showtimeId);

            // Overlap: chỉ có ý nghĩa khi tạo mới. Đặt SAU validate lịch để
            // lỗi nguồn báo trước lỗi lịch? KHÔNG — hợp đồng yêu cầu đọc nguồn,
            // validate, resolve giá TRƯỚC khi ghi inventory; overlap là điều
            // kiện lịch, đứng trước để suất trùng không phải chạy tới giá.
            $this->assertRoomFree($showtime, $showtimeId, $room);

            $nowUtc = $this->databaseNow();
            $this->assertStartsInFuture($showtime, $nowUtc, $showtimeId);

            $cinema = $this->lockCinema((int) $room['cinema_id']);
            $this->assertCinemaActive($cinema, $showtimeId);
            $movie = $this->lockMovie((int) $showtime['movie_id']);
            $this->assertMoviePublished($movie, $showtimeId);

            $seatRows = $this->queries->seatsOfRoom($initialRoomId);
            $this->assertRoomHasSellableSeats($seatRows, $showtimeId);
            $this->assertRowMappingConsistent($seatRows, $showtimeId);

            // Một lần cho cả chốt nhãn lẫn chốt giá: cùng tập loại ghế ACTIVE.
            $activeTypeIds = $this->activeSeatTypeIds($seatRows);
            $typeLabels = $this->seatTypeLabels($seatRows, $activeTypeIds);
            // shortcut: PriceRuleService còn chạy trên `Database` bọc PDO của transaction này (Q-P6-11),
            // chuyển sang connection ở P7.
            $pricing = $this->pricing ?? new PriceRuleService(new PriceRule(new Database(null, $pdo)));
            $prices = $pricing->resolveForSeatTypes(
                (int) $room['cinema_id'],
                $activeTypeIds,
                (string) $showtime['format'],
                new DateTimeImmutable((string) $showtime['starts_at'], new DateTimeZone('UTC')),
                (string) $cinema['timezone']
            );

            // (i) Insert inventory rồi đổi status — CÙNG transaction.
            $inserted = $this->queries->insertInventory($this->snapshotRows(
                $seatRows,
                $initialRoomId,
                $showtimeId,
                $typeLabels,
                $prices
            ));
            if ($inserted !== count($seatRows)) {
                throw PublishException::of(
                    PublishException::INCONSISTENT_STATE,
                    "Suất {$showtimeId}: chèn {$inserted} dòng inventory, cần đúng " . count($seatRows) . '.',
                    ['showtime_id' => $showtimeId, 'status' => $status, 'inventory' => $inserted]
                );
            }

            // `markOpen()` trả số dòng bị ảnh hưởng. 0 ⇒ không còn `draft`
            // (writer lạ đã đổi status, hoặc dòng biến mất). Bỏ qua số này
            // thì publisher commit rồi báo `created` trong khi suất vẫn
            // `draft` nhưng ĐÃ có inventory ⇒ lần publish sau rơi vào nhánh
            // `draft` + inventory > 0 và bị từ chối vĩnh viễn. Phải ném để
            // rollback cả inventory.
            if ($this->queries->markOpen($showtimeId) !== 1) {
                throw PublishException::of(
                    PublishException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} không còn ở trạng thái draft khi chuyển open "
                    . '⇒ đã có thay đổi ngoài protocol, hủy toàn bộ lần công bố.',
                    ['showtime_id' => $showtimeId, 'status' => $status, 'inventory' => count($seatRows)]
                );
            }

            // Đã commit xong ⇒ không còn transaction nào để rollback.
            // Đặt `$opened = false` TRƯỚC khi gọi commit: nếu commit ném lỗi
            // thì transaction CÓ THỂ ĐÃ kết thúc ở server, và catch bên dưới
            // không được cố rollback trên một connection có thể đã hỏng.
            $opened = false;
            $this->commitOrReportUnknown($pdo, $showtimeId, true);

            return [
                'outcome' => self::CREATED,
                'showtimeId' => $showtimeId,
                'totalSeats' => count($seatRows),
            ];
        } catch (Throwable $e) {
            // Chỉ rollback transaction MÌNH ĐÃ MỞ và còn active. Transaction
            // của caller đã bị từ chối ở (a) nên không có khả năng này.
            if ($opened) {
                $this->rollback($pdo, $e, $showtimeId);
            }

            throw $e;
        }
    }

    // ==============================================================
    // Validate nguồn cho tạo mới
    // ==============================================================

    /**
     * `starts_at < ends_at <= occupied_until` và
     * `sales_open_at < sales_close_at <= starts_at`.
     *
     * Cột sales NULL không đủ điều kiện — không xác định được cửa sổ bán thì
     * không mở bán (cùng tiêu chí `PublicCatalogService::bookableShowtimesOfMovie()`).
     *
     * @param array<string,mixed> $showtime
     * @param array<string,mixed> $room
     */
    private function validateSchedule(array $showtime, array $room, int $showtimeId): void
    {
        if ((int) $room['is_active'] !== 1) {
            throw PublishException::of(
                PublishException::ROOM_INACTIVE,
                "Phòng {$room['id']} đang inactive ⇒ không công bố suất {$showtimeId}.",
                ['showtime_id' => $showtimeId, 'room_id' => (int) $room['id']]
            );
        }

        $startsAt = (string) $showtime['starts_at'];
        $endsAt = (string) $showtime['ends_at'];
        $occupiedUntil = (string) $showtime['occupied_until'];
        $salesOpen = $showtime['sales_open_at'];
        $salesClose = $showtime['sales_close_at'];

        // So sánh kiểu chuỗi: cả ba cột đều DATETIME(6) ở cùng định dạng do
        // MySQL trả về ⇒ so chuỗi là so thời gian, giữ microsecond.
        if (!($startsAt < $endsAt)) {
            throw PublishException::of(
                PublishException::INVALID_TIME_WINDOW,
                "Suất {$showtimeId} có starts_at >= ends_at.",
                ['showtime_id' => $showtimeId, 'starts_at' => $startsAt, 'ends_at' => $endsAt]
            );
        }

        if (!($endsAt <= $occupiedUntil)) {
            throw PublishException::of(
                PublishException::INVALID_TIME_WINDOW,
                "Suất {$showtimeId} có ends_at > occupied_until.",
                ['showtime_id' => $showtimeId, 'ends_at' => $endsAt, 'occupied_until' => $occupiedUntil]
            );
        }

        if ($salesOpen === null || $salesClose === null) {
            throw PublishException::of(
                PublishException::INVALID_TIME_WINDOW,
                "Suất {$showtimeId} thiếu sales_open_at/sales_close_at ⇒ không xác định được cửa sổ bán.",
                ['showtime_id' => $showtimeId, 'sales_open_at' => $salesOpen, 'sales_close_at' => $salesClose]
            );
        }

        if (!((string) $salesOpen < (string) $salesClose)) {
            throw PublishException::of(
                PublishException::INVALID_TIME_WINDOW,
                "Suất {$showtimeId} có sales_open_at >= sales_close_at.",
                ['showtime_id' => $showtimeId]
            );
        }

        if (!((string) $salesClose <= $startsAt)) {
            throw PublishException::of(
                PublishException::INVALID_TIME_WINDOW,
                "Suất {$showtimeId} có sales_close_at > starts_at.",
                ['showtime_id' => $showtimeId, 'sales_close_at' => (string) $salesClose]
            );
        }
    }

    /**
     * Chặn nếu phòng đang có suất khác chiếm khoảng này.
     *
     * @param array<string,mixed> $showtime
     * @param array<string,mixed> $room
     */
    private function assertRoomFree(array $showtime, int $showtimeId, array $room): void
    {
        $conflicts = $this->queries->findOverlapping(
            $showtimeId,
            (int) $room['id'],
            (string) $showtime['occupied_until'],
            (string) $showtime['starts_at']
        );

        if ($conflicts === []) {
            return;
        }

        $first = $conflicts[0];
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $conflicts);

        throw PublishException::of(
            PublishException::ROOM_BUSY,
            "Phòng {$room['id']} đang bận: suất {$showtimeId} trùng với suất "
            . implode(', ', $ids) . '.',
            [
                'showtime_id' => $showtimeId,
                'room_id' => (int) $room['id'],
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

    /** @param array<string,mixed> $showtime */
    private function assertStartsInFuture(array $showtime, string $nowUtc, int $showtimeId): void
    {
        if (!($nowUtc < (string) $showtime['starts_at'])) {
            throw PublishException::of(
                PublishException::STARTS_IN_PAST,
                "Suất {$showtimeId} đã bắt đầu (starts_at <= DB now).",
                ['showtime_id' => $showtimeId, 'starts_at' => (string) $showtime['starts_at'], 'db_now' => $nowUtc]
            );
        }
    }

    /**
     * Đồng hồ DB, đọc bằng MỘT statement mới SAU khi đã có khóa — không dùng
     * mốc lấy trước lúc chờ khóa (`docs/database-design.md` mục 6).
     *
     * `UTC_TIMESTAMP(6)`: session có thể để time_zone theo server; đọc UTC
     * tường minh để khớp cột DATETIME(6) vốn lưu UTC.
     */
    private function databaseNow(): string
    {
        return $this->queries->dbNow();
    }

    // ==============================================================
    // Nguồn: rạp, phim, loại ghế
    // ==============================================================

    /**
     * Khóa dòng rạp.
     *
     * Ghi rõ giới hạn: khóa này bảo đảm phim/rạp không BỊ ĐỔI trong lúc ta
     * validate và chèn. Nó KHÔNG ngăn writer khác sửa nguồn nếu writer đó chỉ
     * đọc hoặc đã giữ khóa trước; và nếu một admin sau này đổi `is_active`
     * mà không theo protocol thì thay đổi đó chỉ được thấy ở lần publish sau.
     *
     * `is_active`/timezone luôn có mặt ở đây: FK RESTRICT từ `rooms` bảo đảm
     * rạp tồn tại, nên `null` là trường hợp không thể xảy ra — gọi
     * `assertCinemaActive()` vẫn giữ nguyên để không dựa vào điều đó.
     *
     * @return array{id:int,timezone:string,is_active:int}|null
     */
    private function lockCinema(int $cinemaId): ?array
    {
        $row = $this->queries->lockCinema($cinemaId);

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'timezone' => (string) $row['timezone'],
            'is_active' => (int) $row['is_active'],
        ];
    }

    /**
     * @param array{id:int,timezone:string,is_active:int}|null $cinema
     */
    private function assertCinemaActive(?array $cinema, int $showtimeId): void
    {
        if ($cinema === null) {
            throw PublishException::of(
                PublishException::CINEMA_INACTIVE,
                "Rạp của phòng của suất {$showtimeId} không tồn tại.",
                ['showtime_id' => $showtimeId]
            );
        }

        if ($cinema['is_active'] !== 1) {
            throw PublishException::of(
                PublishException::CINEMA_INACTIVE,
                "Rạp {$cinema['id']} đang inactive ⇒ không công bố suất {$showtimeId}.",
                ['showtime_id' => $showtimeId, 'cinema_id' => $cinema['id']]
            );
        }
    }

    /**
     * Khóa dòng phim.
     *
     * @return array{id:int,status:string}|null
     */
    private function lockMovie(int $movieId): ?array
    {
        $row = $this->queries->lockMovie($movieId);

        return $row === null ? null : ['id' => (int) $row['id'], 'status' => (string) $row['status']];
    }

    /** @param array{id:int,status:string}|null $movie */
    private function assertMoviePublished(?array $movie, int $showtimeId): void
    {
        if ($movie === null) {
            throw PublishException::of(
                PublishException::MOVIE_NOT_PUBLISHED,
                "Phim của suất {$showtimeId} không tồn tại.",
                ['showtime_id' => $showtimeId]
            );
        }

        if ($movie['status'] !== 'published') {
            throw PublishException::of(
                PublishException::MOVIE_NOT_PUBLISHED,
                "Phim {$movie['id']} có status '{$movie['status']}', không phải published.",
                ['showtime_id' => $showtimeId, 'movie_id' => $movie['id'], 'movie_status' => $movie['status']]
            );
        }
    }

    /**
     * `seat_type_id => name` cho các loại ghế xuất hiện trong phòng.
     *
     * Đọc MỘT lần cho mọi loại ghế. `seat_type_snapshot` là chuỗi HIỂN THỊ
     * tự do (schema không chốt phải là `code`), nên lấy `name` — đúng như
     * consumer sơ đồ đang hiển thị.
     *
     * Chỉ loại ghế của ghế ACTIVE mới phải `is_active = 1`: ghế inactive đi
     * vào inventory với `blocked`/`price_vnd = 0` nên không cần giá, và loại
     * của nó có thể đã bị tắt hoàn toàn. Bắt buộc cả loại inactive sẽ chặn
     * đúng những suất chỉ dùng ghế đã bán dứt.
     *
     * @param list<array<string,mixed>> $seatRows
     * @param list<int>                 $requiredActiveTypeIds
     * @return array<int,string>
     */
    private function seatTypeLabels(array $seatRows, array $requiredActiveTypeIds): array
    {
        $ids = [];
        foreach ($seatRows as $seat) {
            $ids[$seat['seat_type_id']] = true;
        }
        $ids = array_keys($ids);
        sort($ids);

        if ($ids === []) {
            return [];
        }

        $labels = [];
        foreach ($this->queries->seatTypes($ids) as $row) {
            $labels[(int) $row['id']] = ['name' => (string) $row['name'], 'is_active' => (int) $row['is_active']];
        }

        $required = array_flip($requiredActiveTypeIds);

        foreach ($ids as $id) {
            if (!isset($labels[$id])) {
                throw PublishException::of(
                    PublishException::SEAT_TYPE_INACTIVE,
                    "Loại ghế {$id} không tồn tại.",
                    ['seat_type_id' => $id]
                );
            }

            // Loại ghế inactive KHÔNG có giá trong bất kỳ hợp đồng giá nào
            // (resolver chỉ lấy `is_active = 1` của `price_rules`, không lọc
            // `seat_types`), nên để require giá sẽ ra MISSING — một lý do sai.
            // Báo đúng nguyên nhân.
            if ($labels[$id]['is_active'] !== 1 && isset($required[$id])) {
                throw PublishException::of(
                    PublishException::SEAT_TYPE_INACTIVE,
                    "Loại ghế {$id} đang inactive ⇒ không thể chốt giá cho suất.",
                    ['seat_type_id' => $id]
                );
            }
        }

        return array_map(static fn (array $t): string => $t['name'], $labels);
    }

    /**
     * Loại ghế của các ghế ACTIVE — chỉ những loại này cần giá.
     *
     * Ghế inactive đi vào inventory với `price_vnd = 0` và KHÔNG cần rule.
     *
     * @param list<array<string,mixed>> $seatRows
     * @return list<int>
     */
    private function activeSeatTypeIds(array $seatRows): array
    {
        $ids = [];
        foreach ($seatRows as $seat) {
            if ($seat['is_active'] === 1) {
                $ids[$seat['seat_type_id']] = true;
            }
        }

        return array_keys($ids);
    }

    // ==============================================================
    // Layout
    // ==============================================================

    /** @param list<array<string,mixed>> $seatRows */
    private function assertRoomHasSellableSeats(array $seatRows, int $showtimeId): void
    {
        if ($seatRows === []) {
            throw PublishException::of(
                PublishException::NO_SEATS,
                "Phòng không có ghế nào ⇒ suất {$showtimeId} không có tồn để bán.",
                ['showtime_id' => $showtimeId]
            );
        }

        foreach ($seatRows as $seat) {
            if ($seat['is_active'] === 1) {
                return;
            }
        }

        throw PublishException::of(
            PublishException::NO_ACTIVE_SEAT,
            "Phòng chỉ có ghế inactive ⇒ suất {$showtimeId} không có ghế bán được.",
            ['showtime_id' => $showtimeId, 'seat_count' => count($seatRows)]
        );
    }

    /**
     * Ánh xạ `row_label` ⇄ `row_index` phải nhất quán trên TOÀN BỘ tập ghế,
     * kể cả ghế inactive — đúng ba điều kiện consumer đã có
     * (`SeatMapPresenter::useSnapshotRowIndex()`):
     *   1. mọi ghế có `row_index` trong miền cột (> 0);
     *   2. mỗi nhóm hàng (theo nhãn) chỉ có MỘT `row_index`;
     *   3. một `row_index` không đại diện cho NHIỀU nhóm hàng khác nhau.
     *
     * Vì sao kiểm cả ghế inactive: ghế inactive VẪN được ghi vào inventory
     * (blocked) và vẫn hiện trên sơ đồ ⇒ một ghế inactive có `row_index` sai
     * làm hỏng chế độ sắp hàng của CẢ suất.
     *
     * @param list<array<string,mixed>> $seatRows
     */
    private function assertRowMappingConsistent(array $seatRows, int $showtimeId): void
    {
        /** @var array<string,int> $indexByLabel */
        $indexByLabel = [];
        $collisions = [];

        foreach ($seatRows as $seat) {
            $index = $seat['row_index'];
            if ($index <= 0 || $index > self::MAX_ROW_INDEX) {
                throw PublishException::of(
                    PublishException::INVALID_ROW_MAPPING,
                    "Ghế {$seat['code']} có row_index {$index} ngoài miền của cột "
                    . "(> 0, <= ' . self::MAX_ROW_INDEX . ').",
                    ['showtime_id' => $showtimeId, 'seat_id' => $seat['id'], 'row_index' => $index]
                );
            }

            $label = $seat['row_label'];

            if (isset($indexByLabel[$label])) {
                if ($indexByLabel[$label] !== $index) {
                    throw PublishException::of(
                        PublishException::INVALID_ROW_MAPPING,
                        "Hàng '{$label}' có nhiều row_index khác nhau ({$indexByLabel[$label]} và {$index}).",
                        ['showtime_id' => $showtimeId, 'row_label' => $label]
                    );
                }
                continue;
            }

            $indexByLabel[$label] = $index;
        }

        $seenIndexes = [];
        foreach ($indexByLabel as $label => $index) {
            if (isset($seenIndexes[$index])) {
                $collisions[] = $seenIndexes[$index] . '/' . $label . ' (row_index ' . $index . ')';
                continue;
            }
            $seenIndexes[$index] = $label;
        }

        if ($collisions !== []) {
            throw PublishException::of(
                PublishException::INVALID_ROW_MAPPING,
                'Một row_index đại diện cho nhiều nhóm hàng khác nhau: '
                . implode(', ', $collisions) . '. Sơ đồ bán sẽ gộp/nhân đôi hàng.',
                ['showtime_id' => $showtimeId, 'collisions' => $collisions]
            );
        }
    }

    // ==============================================================
    // Ghi inventory
    // ==============================================================

    /**
     * Dựng snapshot cho mọi ghế trong phòng.
     *
     * - Ghế active: `available` + giá từ `resolveForSeatTypes()`.
     * - Ghế inactive: `blocked` + `price_vnd = 0` (MVP đã chốt đưa vào
     *   `blocked` để sơ đồ hiển thị rõ, không bỏ hẳn khỏi inventory).
     *
     * @param list<array<string,mixed>> $seatRows
     * @param array<int,int>            $prices
     * @param array<int,string>         $typeLabels
     * @return list<array<string,mixed>>
     */
    private function snapshotRows(
        array $seatRows,
        int $roomId,
        int $showtimeId,
        array $typeLabels,
        array $prices
    ): array {
        $out = [];

        foreach ($seatRows as $seat) {
            $active = $seat['is_active'] === 1;
            $typeId = $seat['seat_type_id'];

            $out[] = [
                'showtime_id' => $showtimeId,
                'seat_id' => $seat['id'],
                'room_id' => $roomId,
                'seat_type_id' => $typeId,
                'seat_code_snapshot' => $seat['code'],
                'row_label_snapshot' => $seat['row_label'],
                'col_index_snapshot' => $seat['col_index'],
                'row_index_snapshot' => $seat['row_index'],
                'seat_type_snapshot' => $typeLabels[$typeId] ?? '',
                'price_vnd' => $active ? $prices[$typeId] : 0,
                'status' => $active ? self::SEAT_AVAILABLE : self::SEAT_BLOCKED,
            ];
        }

        return $out;
    }

    // ==============================================================
    // Rollback / commit
    // ==============================================================

    /**
     * Mở transaction. Lỗi BEGIN đi ra nguyên trạng (bản PDO cũ không bọc reason); BEGIN lỡ mở rồi
     * không rollback được ⇒ cùng nhãn "không biết trạng thái cuối" như `rollback()`.
     */
    private function begin(int $showtimeId): PDO
    {
        try {
            return OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw PublishException::of(
                PublishException::COMMIT_OUTCOME_UNKNOWN,
                'Rollback thất bại: trạng thái transaction không còn xác định. '
                . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.',
                [
                    'showtime_id' => $showtimeId,
                    'rollback_error' => $cleanup->getPrevious()?->getMessage(),
                ],
                $cleanup->getPrevious(),
                $cleanup->original
            );
        }
    }

    /**
     * Commit, và nếu commit lỗi thì báo `COMMIT_OUTCOME_UNKNOWN`.
     *
     * Vì sao không để `PDOException` nổi nguyên vẹn: lỗi commit **không**
     * cho biết transaction đã kết thúc ở server hay chưa. Server có thể đã
     * nhận và ghi WAL (⇒ dữ liệu ĐÃ publish) rồi mất xác nhận qua mạng, hoặc
     * chưa nhận gì (⇒ chưa publish). Báo lỗi thường sẽ khiến caller hiểu là
     * "chắc chắn chưa publish" và thử publish lại — lúc đó nếu dữ liệu thực
     * tế ĐÃ publish, lần lại sẽ đi vào nhánh `already_open` và tự nó đúng,
     * nhưng nếu lần lại dùng cơ chế khác (bỏ qua idempotency) thì sẽ sinh
     * trùng. Vì vậy phải báo rõ là **chưa biết**, không phải "chưa publish".
     *
     * `$hasWrites` cho biết commit này có DML hay không:
     * - `true` (đường tạo mới): nếu commit lỗi thì trạng thái `open`/inventory
     *   là **không xác định**.
     * - `false` (đường `already_open`, transaction rỗng): không có DML nào
     *   ⇒ dù commit lỗi thì dữ liệu suất vẫn như cũ, chỉ là khóa có được
     *   giải phóng hay không. Vẫn báo `COMMIT_OUTCOME_UNKNOWN` vì trạng thái
     *   transaction trên connection đó không còn tin được — nhưng nói rõ là
     *   không có thay đổi dữ liệu nào.
     *
     * KHÔNG retry: retry commit là đoán, và có thể commit hai lần.
     */
    private function commitOrReportUnknown(PDO $pdo, int $showtimeId, bool $hasWrites): void
    {
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $commitFailure) {
            throw PublishException::of(
                PublishException::COMMIT_OUTCOME_UNKNOWN,
                $hasWrites
                    ? "Commit của suất {$showtimeId} không xác nhận được: chưa biết suất đã được "
                    . 'công bố hay chưa. KHÔNG retry, KHÔNG dùng lại connection này để phân giải.'
                    : "Commit transaction rỗng của suất {$showtimeId} không xác nhận được. "
                    . 'Không có DML nào trong transaction này nên dữ liệu suất KHÔNG đổi; '
                    . 'tuy vậy connection này không còn tin được.',
                [
                    'showtime_id' => $showtimeId,
                    'has_writes' => $hasWrites,
                    'commit_error' => $commitFailure->getMessage(),
                ],
                $commitFailure
            );
        }
    }

    /**
     * Rollback transaction của publisher.
     *
     * Rollback hỏng là tình huống KHÁC HẲN lỗi trước commit: không có gì
     * được bảo đảm, và ném lại `$original` làm mất thông tin đó. Vì vậy báo
     * riêng bằng `COMMIT_OUTCOME_UNKNOWN` (nhãn dùng chung cho "không biết
     * trạng thái cuối"), nối `$original` làm previous và KHÔNG khuyên dùng
     * lại connection này để phân giải.
     *
     * Không retry: nếu rollback hỏng thì chính connection đó cũng không còn
     * tin được, mà retry commit/rollback trên nó là đoán.
     */
    private function rollback(PDO $pdo, Throwable $original, int $showtimeId): void
    {
        try {
            // DB đã tự rollback (vd deadlock) ⇒ chỉ bỏ connection, lỗi gốc đi tiếp.
            OwnedTransaction::rollBack($this->connection, $pdo);
        } catch (Throwable $rollbackFailure) {
            throw PublishException::of(
                PublishException::COMMIT_OUTCOME_UNKNOWN,
                'Rollback thất bại: trạng thái transaction không còn xác định. '
                . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.',
                [
                    'showtime_id' => $showtimeId,
                    'rollback_error' => $rollbackFailure->getMessage(),
                ],
                $rollbackFailure,
                $original
            );
        }
    }

    // ==============================================================
    // Trạng thái — đọc từ CHECK/schema, không bịa tên
    // ==============================================================

    private static function draftStatus(): string
    {
        return 'draft';
    }

    private static function openStatus(): string
    {
        return 'open';
    }
}