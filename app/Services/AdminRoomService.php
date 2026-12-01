<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * AdminRoomService — tạo phòng kèm lưới ghế và sửa tên/mã phòng từ trang quản trị (Task 5.3).
 *
 * Tạo: một transaction gồm khóa chia sẻ rạp đang hoạt động và loại ghế `standard`, INSERT phòng,
 * INSERT đúng N×M ghế, đếm lại ghế; mọi lỗi giữa chừng ⇒ rollback, không còn phòng hay ghế nào.
 * Trùng `uq_rooms_cinema_code` (UQ thật, không SELECT kiểm trước) ⇒ CODE_CONFLICT, không retry.
 *
 * Sửa: chỉ `code` và `name`. Kích thước, `layout_version`, `is_active`, rạp, ghế và suất chiếu
 * không nằm trong câu ghi nên giữ nguyên. Khóa dòng phòng `FOR UPDATE` (cùng khóa đầu tiên của
 * ShowtimeCreator/Publisher nên không tạo vòng chờ), so token trên dòng ĐÃ KHÓA trước khi xét
 * no-op; UPDATE còn ràng `updated_at <=> token`. No-op không DML nên `updated_at` giữ nguyên.
 * Suất chiếu không chụp mã/tên phòng, nên đổi tên/mã hiển thị ngay ở mọi suất của phòng.
 *
 * Truy vấn chỉ đi qua connection được tiêm; ghi bằng query builder cơ sở để Laravel không tự đặt
 * `updated_at`. Transaction: `OwnedTransaction` (READ COMMITTED, lỗi nào cũng về level 0).
 */
final class AdminRoomService
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';

    /** Trường form tạo phòng. */
    public const CREATE_FIELDS = ['cinema_id', 'code', 'name', 'row_count', 'col_count'];
    /** Trường form sửa phòng (batch 1 không sửa kích thước/sơ đồ ghế). */
    public const UPDATE_FIELDS = ['code', 'name'];

    /** 26 hàng ⇒ nhãn hàng một chữ cái A..Z; cả hai giới hạn nằm trong SMALLINT của schema. */
    public const MAX_ROWS = 26;
    public const MAX_COLS = 30;
    public const DEFAULT_SEAT_TYPE_CODE = 'standard';
    /** Loại ghế admin gán được trên sơ đồ (batch 2); VIP chỉ là metadata, giá VIP ngoài MVP. */
    public const ASSIGNABLE_SEAT_TYPE_CODES = ['standard', 'vip'];
    /** Mỗi request sơ đồ ghế làm đúng một action. */
    public const SEAT_ACTIONS = ['set_type', 'deactivate', 'activate'];

    private const MAX_CODE_LENGTH = 32;
    private const MAX_NAME_LENGTH = 100;
    /** Mã mới/được sửa: chữ/số ASCII, `-`, `_`, bắt đầu bằng chữ/số. Mã cũ khác dạng vẫn giữ được. */
    private const CODE_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_-]{0,31}\z/D';

    private const SQL_DATETIME = 'Y-m-d H:i:s.u';
    private const TOKEN_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\z/D';
    private const CODE_INDEX = 'uq_rooms_cinema_code';
    private const MYSQL_DUPLICATE_KEY = 1062;

    /** Cột của dòng phòng đã khóa: đủ cho token và kiểm cột ngoài form không đổi. */
    private const LOCK_COLUMNS = ['id', 'cinema_id', 'code', 'name', 'row_count', 'col_count', 'layout_version', 'is_active', 'updated_at'];

    /** Token mới luôn lớn hơn token cũ (kể cả khi đồng hồ DB lùi); NULL cũ thì lấy giờ DB. Cùng công thức phim. */
    private const NEXT_UPDATED_AT = 'COALESCE(GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND), UTC_TIMESTAMP(6))';

    public function __construct(private readonly Connection $connection)
    {
    }

    // ==============================================================
    // Đọc cho trang/API quản trị (không khóa)
    // ==============================================================

    /**
     * Trang danh sách quản trị (mọi phòng, kể cả inactive), mới tạo trước.
     *
     * @return list<array<string,mixed>>
     */
    public function findAdminPage(int $limit, int $offset): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new InvalidArgumentException('Admin room pagination is outside the supported range.');
        }

        return $this->rows($this->connection->table('rooms as r')
            ->join('cinemas as c', 'c.id', '=', 'r.cinema_id')
            ->select(['r.id', 'r.code', 'r.name', 'r.row_count', 'r.col_count', 'r.is_active', 'r.updated_at', 'c.name as cinema_name'])
            ->selectSub($this->seatCount(false), 'seat_count')
            ->orderByDesc('r.id')
            ->limit($limit)
            ->offset($offset));
    }

    /**
     * Chi tiết quản trị kèm rạp và số ghế (tổng / đang hoạt động).
     *
     * @return array<string,mixed>|null
     */
    public function findAdminById(int $roomId): ?array
    {
        $row = $this->connection->table('rooms as r')
            ->join('cinemas as c', 'c.id', '=', 'r.cinema_id')
            ->select([
                'r.id', 'r.cinema_id', 'c.code as cinema_code', 'c.name as cinema_name',
                'r.code', 'r.name', 'r.row_count', 'r.col_count', 'r.layout_version', 'r.is_active',
                'r.created_at', 'r.updated_at',
            ])
            ->selectSub($this->seatCount(false), 'seat_count')
            ->selectSub($this->seatCount(true), 'active_seat_count')
            ->where('r.id', $roomId)
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Rạp đang hoạt động cho dropdown tạo phòng.
     * shortcut: không phân trang, cần nâng cấp khi số rạp lên vài trăm.
     *
     * @return list<array<string,mixed>>
     */
    public function listActiveCinemasForAdmin(): array
    {
        return $this->rows($this->connection->table('cinemas')
            ->select(['id', 'code', 'name'])
            ->where('is_active', 1)
            ->orderBy('name')
            ->orderBy('id'));
    }

    /**
     * Sơ đồ ghế: mọi ghế (kể cả inactive) kèm mã loại ghế, theo hàng rồi cột.
     *
     * @return list<array{id:int,code:string,row_label:string,row_index:int,col_index:int,seat_type_code:string,is_active:int}>
     */
    public function findSeatMap(int $roomId): array
    {
        $rows = $this->rows($this->connection->table('seats as s')
            ->join('seat_types as t', 't.id', '=', 's.seat_type_id')
            ->select(['s.id', 's.code', 's.row_label', 's.row_index', 's.col_index', 't.code as seat_type_code', 's.is_active'])
            ->where('s.room_id', $roomId)
            ->orderBy('s.row_index')
            ->orderBy('s.col_index')
            ->orderBy('s.id'));

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'code' => (string) $row['code'],
            'row_label' => (string) $row['row_label'],
            'row_index' => (int) $row['row_index'],
            'col_index' => (int) $row['col_index'],
            'seat_type_code' => (string) $row['seat_type_code'],
            'is_active' => (int) $row['is_active'],
        ], $rows);
    }

    /**
     * Loại ghế admin gán được và đang hoạt động, giữ đúng thứ tự `ASSIGNABLE_SEAT_TYPE_CODES`.
     *
     * @return list<array{code:string,name:string}>
     */
    public function listAssignableSeatTypes(): array
    {
        $byCode = [];
        foreach ($this->rows($this->connection->table('seat_types')
            ->select(['code', 'name'])
            ->where('is_active', 1)
            ->whereIn('code', self::ASSIGNABLE_SEAT_TYPE_CODES)) as $row) {
            $byCode[(string) $row['code']] = ['code' => (string) $row['code'], 'name' => (string) $row['name']];
        }

        $ordered = [];
        foreach (self::ASSIGNABLE_SEAT_TYPE_CODES as $code) {
            if (isset($byCode[$code])) {
                $ordered[] = $byCode[$code];
            }
        }
        return $ordered;
    }

    /**
     * @param array<string,string> $fields Năm trường form dạng chuỗi.
     * @return array{outcome:string,roomId:int,seatCount:int,updatedAt:string}
     *
     * @throws RoomException Từ chối nghiệp vụ hoặc kết quả transaction không xác nhận được.
     * @throws PDOException  Lỗi storage trước commit, đã rollback.
     */
    public function create(array $fields): array
    {
        $row = $this->normalizeCreate($fields);
        $expectedSeats = $row['row_count'] * $row['col_count'];

        $this->assertNoCallerTransaction(null);
        $pdo = $this->begin(null);

        $roomId = null;
        $opened = true;
        $dmlAttempted = false;
        try {
            if (!$this->lockActiveCinema($row['cinema_id'])) {
                throw $this->invalid('cinema_id', 'Rạp không tồn tại hoặc không còn hoạt động.');
            }
            $seatTypeId = $this->lockActiveSeatTypeId(self::DEFAULT_SEAT_TYPE_CODE);
            if ($seatTypeId === null) {
                throw RoomException::of(
                    RoomException::SEAT_TYPE_UNAVAILABLE,
                    'Không có loại ghế "' . self::DEFAULT_SEAT_TYPE_CODE . '" đang hoạt động để sinh ghế.'
                );
            }

            // Ghi nhận TRƯỚC lời gọi DML vì execute() có thể đã gửi INSERT rồi mới ném lỗi.
            $dmlAttempted = true;
            try {
                $roomId = $this->insertRoom($row);
            } catch (PDOException $e) {
                throw $this->codeConflictOr($e, null);
            }

            $inserted = $this->insertGrid($roomId, $seatTypeId, $row['row_count'], $row['col_count']);
            $counted = $this->connection->table('seats')->where('room_id', $roomId)->count();
            $written = $this->lockRoom($roomId);
            $token = $written === null ? null : $this->storedMoment($written['updated_at'], $roomId);
            if ($inserted !== $expectedSeats || $counted !== $expectedSeats || $token === null) {
                throw RoomException::of(
                    RoomException::INCONSISTENT_STATE,
                    "Phòng {$roomId} vừa tạo có {$counted} ghế (chèn {$inserted}), cần đúng {$expectedSeats}.",
                    ['room_id' => $roomId]
                );
            }

            $opened = false;
            $this->commitOrReport($pdo, $roomId, true);

            return [
                'outcome' => self::CREATED,
                'roomId' => $roomId,
                'seatCount' => $expectedSeats,
                'updatedAt' => $token,
            ];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReport($pdo, $e, $roomId, $dmlAttempted);
            }
            throw $e;
        }
    }

    /**
     * @param array<string,string> $fields `code` và `name` dạng chuỗi.
     * @return array{outcome:string,roomId:int,updatedAt:?string} `updatedAt` chỉ null khi `unchanged`
     *         trên dòng legacy chưa có updated_at.
     *
     * @throws RoomException
     * @throws PDOException
     */
    public function update(int $roomId, ?string $expectedUpdatedAt, array $fields): array
    {
        if ($roomId <= 0) {
            throw new InvalidArgumentException('roomId phải là số nguyên dương.');
        }
        $this->assertToken($expectedUpdatedAt);
        $row = $this->normalizeUpdate($fields);

        $this->assertNoCallerTransaction($roomId);
        $pdo = $this->begin($roomId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->lockRoom($roomId);
            if ($current === null) {
                throw RoomException::of(RoomException::NOT_FOUND, "Phòng {$roomId} không tồn tại.", ['room_id' => $roomId]);
            }
            if ($this->storedMoment($current['updated_at'], $roomId) !== $expectedUpdatedAt) {
                throw RoomException::of(
                    RoomException::STALE,
                    "Phòng {$roomId} đã được sửa sau lần đọc của caller.",
                    ['room_id' => $roomId]
                );
            }

            // Mã/tên cũ khác dạng hiện hành được giữ nguyên; chỉ giá trị được sửa bị kiểm dạng.
            if ($row['code'] !== (string) $current['code']) {
                $this->assertNewCode($row['code']);
            }
            if ($row['name'] !== (string) $current['name']) {
                $this->assertNewName($row['name']);
            }

            if ($row['code'] === (string) $current['code'] && $row['name'] === (string) $current['name']) {
                $opened = false;
                $this->commitOrReport($pdo, $roomId, false);
                return ['outcome' => self::UNCHANGED, 'roomId' => $roomId, 'updatedAt' => $expectedUpdatedAt];
            }

            $dmlAttempted = true;
            try {
                $affected = $this->updateRoom($roomId, $expectedUpdatedAt, ['code' => $row['code'], 'name' => $row['name']]);
            } catch (PDOException $e) {
                throw $this->codeConflictOr($e, $roomId);
            }
            $newToken = $this->assertWritten($roomId, $affected, $expectedUpdatedAt, $current);

            $opened = false;
            $this->commitOrReport($pdo, $roomId, true);

            return ['outcome' => self::UPDATED, 'roomId' => $roomId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReport($pdo, $e, $roomId, $dmlAttempted);
            }
            throw $e;
        }
    }

    /**
     * Đổi loại / khóa / mở ghế theo lô trong MỘT transaction (Task 5.3 batch 2).
     * Thứ tự khóa: phòng `FOR UPDATE` → loại ghế `FOR SHARE` → ghế `FOR UPDATE` (id tăng).
     * Không chạm `showtime_seats`: suất đã publish giữ snapshot, chỉ lần publish sau thấy thay đổi.
     *
     * @param list<int> $seatIds
     * @return array{outcome:string,roomId:int,changedCount:int,updatedAt:?string}
     *
     * @throws RoomException
     * @throws PDOException
     */
    public function updateSeats(int $roomId, ?string $expectedUpdatedAt, string $action, array $seatIds, ?string $seatTypeCode): array
    {
        // Validate toàn bộ input trước mọi SQL.
        if ($roomId <= 0 || !in_array($action, self::SEAT_ACTIONS, true) || $seatIds === []) {
            throw new InvalidArgumentException('roomId, action hoặc seatIds không hợp lệ.');
        }
        $this->assertToken($expectedUpdatedAt);
        $setType = $action === 'set_type';
        // `seat_type_code` bắt buộc với set_type và bị cấm với khóa/mở (controller đã chặn ⇒ 400).
        if (!$setType && $seatTypeCode !== null) {
            throw new InvalidArgumentException('seat_type_code chỉ dùng với set_type.');
        }
        if ($setType && ($seatTypeCode === null || !in_array($seatTypeCode, self::ASSIGNABLE_SEAT_TYPE_CODES, true))) {
            throw $this->invalid('seat_type_code', 'seat_type_code phải là một trong: '
                . implode(', ', self::ASSIGNABLE_SEAT_TYPE_CODES) . '.');
        }
        // Trùng id ⇒ từ chối cả lô trước khi lấy PDO/mở transaction/khóa (cùng contract 422 seat_ids).
        if (count(array_unique($seatIds)) !== count($seatIds)) {
            throw $this->invalid('seat_ids', 'seat_ids phải là các ghế khác nhau thuộc phòng này.');
        }

        $this->assertNoCallerTransaction($roomId);
        $pdo = $this->begin($roomId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->lockRoom($roomId);
            if ($current === null) {
                throw RoomException::of(RoomException::NOT_FOUND, "Phòng {$roomId} không tồn tại.", ['room_id' => $roomId]);
            }
            // Token so trên dòng ĐÃ KHÓA, trước mọi DML: sai ⇒ cả lô bị từ chối.
            if ($this->storedMoment($current['updated_at'], $roomId) !== $expectedUpdatedAt) {
                throw RoomException::of(
                    RoomException::STALE,
                    "Phòng {$roomId} đã được sửa sau lần đọc sơ đồ của caller.",
                    ['room_id' => $roomId]
                );
            }
            // Chỉ set_type cần (và khóa) loại ghế; khóa/mở không chạm seat_types.
            $seatTypeId = null;
            if ($setType) {
                $seatTypeId = $this->lockActiveSeatTypeId((string) $seatTypeCode);
                if ($seatTypeId === null) {
                    throw RoomException::of(
                        RoomException::SEAT_TYPE_UNAVAILABLE,
                        "Loại ghế \"{$seatTypeCode}\" không còn hoạt động.",
                        ['room_id' => $roomId]
                    );
                }
            }
            $locked = $this->lockSeats($roomId, $seatIds);
            // Mọi id phải là ghế của ĐÚNG phòng này; thiếu một ⇒ từ chối cả lô, không nói id nào sai.
            if (count($locked) !== count($seatIds)) {
                throw $this->invalid('seat_ids', 'seat_ids phải là các ghế khác nhau thuộc phòng này.');
            }

            // Chỉ ghế khác trạng thái đích mới được ghi và được đếm.
            $targetActive = $action === 'activate' ? 1 : 0;
            $toChange = [];
            foreach ($locked as $seat) {
                $differs = $setType ? $seat['seat_type_id'] !== $seatTypeId : $seat['is_active'] !== $targetActive;
                if ($differs) {
                    $toChange[] = $seat['id'];
                }
            }

            // Không ghế nào cần đổi ⇒ không DML, không touch: token giữ nguyên.
            if ($toChange === []) {
                $opened = false;
                $this->commitOrReport($pdo, $roomId, false);
                return ['outcome' => self::UNCHANGED, 'roomId' => $roomId, 'changedCount' => 0, 'updatedAt' => $expectedUpdatedAt];
            }

            $dmlAttempted = true;
            $affected = $setType
                ? $this->updateSeatColumns($roomId, $toChange, ['seat_type_id' => (int) $seatTypeId])
                : $this->updateSeatColumns($roomId, $toChange, ['is_active' => $targetActive]);
            if ($affected !== count($toChange)) {
                throw RoomException::of(
                    RoomException::INCONSISTENT_STATE,
                    "Phòng {$roomId}: đổi {$affected} ghế, cần đúng " . count($toChange) . '.',
                    ['room_id' => $roomId]
                );
            }
            $touched = $this->updateRoom($roomId, $expectedUpdatedAt, []);
            $newToken = $this->assertWritten($roomId, $touched, $expectedUpdatedAt, $current);

            $opened = false;
            $this->commitOrReport($pdo, $roomId, true);

            return ['outcome' => self::UPDATED, 'roomId' => $roomId, 'changedCount' => count($toChange), 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReport($pdo, $e, $roomId, $dmlAttempted);
            }
            throw $e;
        }
    }

    // ==============================================================
    // Dưới khóa
    // ==============================================================

    /**
     * Đúng một dòng được ghi; đọc lại trong cùng transaction thấy token mới lớn hơn và kích thước,
     * layout_version, is_active, rạp không đổi.
     *
     * @param array<string,mixed> $before Dòng đã khóa trước khi ghi.
     */
    private function assertWritten(int $roomId, int $affected, ?string $previousToken, array $before): string
    {
        if ($affected !== 1) {
            throw RoomException::of(
                RoomException::INCONSISTENT_STATE,
                "Phòng {$roomId} không cập nhật được chính xác một dòng dưới khóa (ảnh hưởng {$affected}).",
                ['room_id' => $roomId, 'affected' => $affected]
            );
        }

        $written = $this->lockRoom($roomId);
        $token = $written === null ? null : $this->storedMoment($written['updated_at'], $roomId);
        $unchanged = ['cinema_id', 'row_count', 'col_count', 'layout_version', 'is_active'];
        $kept = $written !== null
            && array_intersect_key($written, array_flip($unchanged)) == array_intersect_key($before, array_flip($unchanged));
        if ($token === null || ($previousToken !== null && !($token > $previousToken)) || !$kept) {
            throw RoomException::of(
                RoomException::INCONSISTENT_STATE,
                "Phòng {$roomId} không có token mới hợp lệ hoặc đổi cột ngoài form sau khi ghi.",
                ['room_id' => $roomId]
            );
        }
        return $token;
    }

    /** Trùng UQ (rạp, mã phòng) ⇒ CODE_CONFLICT; lỗi khác (kể cả trùng UQ khác) đi ra nguyên trạng. */
    private function codeConflictOr(PDOException $e, ?int $roomId): Throwable
    {
        $info = $e->errorInfo;
        $isCodeConflict = is_array($info)
            && (int) ($info[1] ?? 0) === self::MYSQL_DUPLICATE_KEY
            && str_contains((string) ($info[2] ?? ''), self::CODE_INDEX);

        return $isCodeConflict
            ? RoomException::of(RoomException::CODE_CONFLICT, 'Mã phòng đã dùng trong rạp này.', ['room_id' => $roomId], $e)
            : $e;
    }

    // ==============================================================
    // SQL dưới transaction (chỉ qua connection được tiêm)
    // ==============================================================

    /** @return array<string,mixed>|null Dòng phòng khóa `FOR UPDATE`. */
    private function lockRoom(int $roomId): ?array
    {
        $row = $this->connection->table('rooms')
            ->select(self::LOCK_COLUMNS)
            ->where('id', $roomId)
            ->lockForUpdate()
            ->first();

        return $row === null ? null : (array) $row;
    }

    /** Khóa chia sẻ rạp đang hoạt động; `false` = không có hoặc inactive. */
    private function lockActiveCinema(int $cinemaId): bool
    {
        return $this->connection->table('cinemas')
            ->select('id')
            ->where('id', $cinemaId)
            ->where('is_active', 1)
            ->sharedLock()
            ->first() !== null;
    }

    /** Id loại ghế đang hoạt động theo mã, khóa chia sẻ. `null` = không có. */
    private function lockActiveSeatTypeId(string $code): ?int
    {
        $row = $this->connection->table('seat_types')
            ->select('id')
            ->where('code', $code)
            ->where('is_active', 1)
            ->sharedLock()
            ->first();

        return $row === null ? null : (int) $row->id;
    }

    /**
     * Phòng mới active, layout_version 1. Trùng `uq_rooms_cinema_code` nổi lên dạng PDOException 1062.
     *
     * @param array{cinema_id:int,code:string,name:string,row_count:int,col_count:int} $row
     */
    private function insertRoom(array $row): int
    {
        $now = $this->connection->raw('UTC_TIMESTAMP(6)');

        return (int) $this->connection->table('rooms')->insertGetId($row + [
            'layout_version' => 1,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Sinh lưới `$rowCount × $colCount` ghế active cùng một loại bằng MỘT câu INSERT nhiều dòng.
     * Hàng 1..N có nhãn A..; mã ghế `<nhãn><cột>`. Dùng `affectingStatement()` để biết đúng số dòng
     * đã chèn (builder `insert()` chỉ trả bool).
     */
    private function insertGrid(int $roomId, int $seatTypeId, int $rowCount, int $colCount): int
    {
        if ($rowCount < 1 || $rowCount > self::MAX_ROWS || $colCount < 1) {
            throw new InvalidArgumentException('Seat grid is outside the supported range.');
        }

        $values = [];
        $params = [];
        for ($row = 1; $row <= $rowCount; $row++) {
            $label = chr(ord('A') + $row - 1);
            for ($col = 1; $col <= $colCount; $col++) {
                $values[] = '(?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))';
                array_push($params, $roomId, $seatTypeId, $label . $col, $label, $row, $col);
            }
        }

        return $this->connection->affectingStatement(
            'insert into `seats` (`room_id`, `seat_type_id`, `code`, `row_label`, `row_index`, `col_index`, '
            . '`is_active`, `created_at`, `updated_at`) values ' . implode(', ', $values),
            $params
        );
    }

    /**
     * Ghi `code`/`name` (hoặc không cột nào: chỉ tăng token sau khi sơ đồ ghế đổi); kích thước,
     * layout_version, is_active và rạp không có trong SET. Ràng `updated_at <=> token`.
     *
     * @param array<string,string> $columns
     */
    private function updateRoom(int $roomId, ?string $expectedUpdatedAt, array $columns): int
    {
        return $this->connection->table('rooms')
            ->where('id', $roomId)
            ->whereRaw('`updated_at` <=> ?', [$expectedUpdatedAt])
            ->update($columns + ['updated_at' => $this->connection->raw(self::NEXT_UPDATED_AT)]);
    }

    /**
     * Khóa `FOR UPDATE` các ghế được chọn CỦA ĐÚNG phòng, id tăng dần; id lạ không có trong kết quả.
     *
     * @param list<int> $seatIds
     * @return list<array{id:int,seat_type_id:int,is_active:int}>
     */
    private function lockSeats(int $roomId, array $seatIds): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'seat_type_id' => (int) $row['seat_type_id'],
            'is_active' => (int) $row['is_active'],
        ], $this->rows($this->connection->table('seats')
            ->select(['id', 'seat_type_id', 'is_active'])
            ->where('room_id', $roomId)
            ->whereIn('id', $seatIds)
            ->orderBy('id')
            ->lockForUpdate()));
    }

    /**
     * Đổi loại hoặc khóa/mở các ghế đã khóa; ràng `room_id` để id lạ không ghi sang phòng khác.
     *
     * @param list<int> $seatIds
     * @param array<string,int> $columns
     */
    private function updateSeatColumns(int $roomId, array $seatIds, array $columns): int
    {
        return $this->connection->table('seats')
            ->where('room_id', $roomId)
            ->whereIn('id', $seatIds)
            ->update($columns + ['updated_at' => $this->connection->raw('UTC_TIMESTAMP(6)')]);
    }

    /** Subquery đếm ghế của `r.id` (chỉ ghế active nếu `$activeOnly`). */
    private function seatCount(bool $activeOnly): Builder
    {
        $query = $this->connection->table('seats as s')->selectRaw('COUNT(*)')->whereColumn('s.room_id', 'r.id');

        return $activeOnly ? $query->where('s.is_active', 1) : $query;
    }

    /** @return list<array<string,mixed>> */
    private function rows(Builder $query): array
    {
        return array_map(static fn (object $row): array => (array) $row, $query->get()->all());
    }

    // ==============================================================
    // Validate — input (trước mọi SQL)
    // ==============================================================

    /**
     * @param array<string,string> $fields
     * @return array{cinema_id:int,code:string,name:string,row_count:int,col_count:int}
     */
    private function normalizeCreate(array $fields): array
    {
        $this->assertUtf8Strings($fields, self::CREATE_FIELDS);
        $this->assertNewCode($fields['code']);
        $this->assertNewName($fields['name']);

        return [
            'cinema_id' => $this->positiveId('cinema_id', $fields['cinema_id']),
            'code' => $fields['code'],
            'name' => $fields['name'],
            'row_count' => $this->dimension('row_count', $fields['row_count'], self::MAX_ROWS),
            'col_count' => $this->dimension('col_count', $fields['col_count'], self::MAX_COLS),
        ];
    }

    /**
     * @param array<string,string> $fields
     * @return array{code:string,name:string}
     */
    private function normalizeUpdate(array $fields): array
    {
        $this->assertUtf8Strings($fields, self::UPDATE_FIELDS);

        return ['code' => $fields['code'], 'name' => $fields['name']];
    }

    /**
     * @param array<string,string> $fields
     * @param list<string> $names
     */
    private function assertUtf8Strings(array $fields, array $names): void
    {
        foreach ($names as $field) {
            if (!isset($fields[$field]) || !is_string($fields[$field]) || !mb_check_encoding($fields[$field], 'UTF-8')) {
                throw $this->invalid($field, "{$field} phải là chuỗi UTF-8.");
            }
        }
    }

    private function assertNewCode(string $code): void
    {
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw $this->invalid('code', 'code gồm 1..' . self::MAX_CODE_LENGTH
                . ' ký tự chữ/số ASCII, "-" hoặc "_", bắt đầu bằng chữ/số.');
        }
    }

    private function assertNewName(string $name): void
    {
        if (
            trim($name) === ''
            || preg_match('/[\x00-\x1F\x7F\x{80}-\x{9F}]/u', $name) === 1
            || mb_strlen($name) > self::MAX_NAME_LENGTH
        ) {
            throw $this->invalid('name', 'name không rỗng, tối đa ' . self::MAX_NAME_LENGTH . ' ký tự, không chứa ký tự điều khiển.');
        }
    }

    private function positiveId(string $field, string $value): int
    {
        $parsed = preg_match('/\A[1-9][0-9]*\z/D', $value) === 1 ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($parsed === false) {
            throw $this->invalid($field, "{$field} phải là id số nguyên dương.");
        }
        return $parsed;
    }

    private function dimension(string $field, string $value, int $max): int
    {
        if (preg_match('/\A[1-9][0-9]{0,1}\z/D', $value) !== 1 || (int) $value > $max) {
            throw $this->invalid($field, "{$field} phải là số nguyên 1..{$max}.");
        }
        return (int) $value;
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

    private function invalid(string $field, string $message): RoomException
    {
        return RoomException::of(RoomException::INVALID_INPUT, $message, ['field' => $field]);
    }

    // ==============================================================
    // Chuẩn hoá thời gian
    // ==============================================================

    /** DATETIME(6) đọc từ DB → `Y-m-d H:i:s.uuuuuu`, hoặc null. */
    private function storedMoment(mixed $value, int $roomId): ?string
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

        throw RoomException::of(
            RoomException::INCONSISTENT_STATE,
            "Phòng {$roomId} có updated_at sai định dạng DATETIME.",
            ['room_id' => $roomId]
        );
    }

    // ==============================================================
    // Transaction
    // ==============================================================

    private function assertNoCallerTransaction(?int $roomId): void
    {
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw RoomException::of(
                RoomException::CALLER_TRANSACTION,
                'AdminRoomService sở hữu transaction nên không chạy được trong transaction của caller.',
                ['room_id' => $roomId]
            );
        }
    }

    private function begin(?int $roomId): PDO
    {
        try {
            return OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw RoomException::of(
                RoomException::ROLLBACK_FAILED,
                'Rollback ghi phòng thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
                [
                    'room_id' => $roomId,
                    'dml_attempted' => false,
                    'rollback_error' => $cleanup->getPrevious()?->getMessage(),
                    'original_error' => $cleanup->original->getMessage(),
                ],
                $cleanup->getPrevious()
            );
        } catch (Throwable $beginFailure) {
            throw RoomException::of(
                RoomException::TRANSACTION_BEGIN_FAILED,
                'Không mở được transaction ghi phòng; dữ liệu không đổi.',
                ['room_id' => $roomId, 'begin_error' => $beginFailure->getMessage()],
                $beginFailure
            );
        }
    }

    /**
     * Commit lỗi khi đã ghi ⇒ CHƯA BIẾT dữ liệu đã lưu hay chưa (không retry); commit lỗi
     * khi không ghi gì ⇒ dữ liệu chắc chắn không đổi. Cả hai trường hợp connection đã bị ngắt.
     */
    private function commitOrReport(PDO $pdo, ?int $roomId, bool $hasWrites): void
    {
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $commitFailure) {
            throw RoomException::of(
                $hasWrites ? RoomException::COMMIT_OUTCOME_UNKNOWN : RoomException::TRANSACTION_CLOSE_FAILED,
                $hasWrites
                    ? 'Commit ghi phòng không xác nhận được; chưa biết đã lưu hay chưa. KHÔNG retry, KHÔNG dùng lại connection này.'
                    : 'Không đóng được transaction không ghi; dữ liệu không đổi. KHÔNG dùng lại connection này.',
                [
                    'room_id' => $roomId,
                    'has_writes' => $hasWrites,
                    'commit_error' => $commitFailure->getMessage(),
                ],
                $commitFailure
            );
        }
    }

    /** DB đã tự rollback (vd deadlock) thì chỉ ngắt connection và để lỗi gốc đi tiếp. */
    private function rollbackOrReport(PDO $pdo, Throwable $original, ?int $roomId, bool $dmlAttempted): void
    {
        try {
            OwnedTransaction::rollBack($this->connection, $pdo);
        } catch (Throwable $rollbackFailure) {
            throw RoomException::of(
                RoomException::ROLLBACK_FAILED,
                'Rollback ghi phòng thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
                [
                    'room_id' => $roomId,
                    'dml_attempted' => $dmlAttempted,
                    'rollback_error' => $rollbackFailure->getMessage(),
                    'original_error' => $original->getMessage(),
                ],
                $rollbackFailure
            );
        }
    }
}
