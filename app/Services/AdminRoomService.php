<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Legacy\Models\Room;
use App\Legacy\Models\Seat;
use DateTimeImmutable;
use DateTimeZone;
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

    private readonly Room $rooms;
    private readonly Seat $seats;

    public function __construct(private readonly Database $database)
    {
        $this->rooms = new Room($database);
        $this->seats = new Seat($database);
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

        $pdo = $this->database->pdo();
        $this->assertNoCallerTransaction($pdo, null);
        $this->begin($pdo, null);

        $roomId = null;
        $opened = true;
        $dmlAttempted = false;
        try {
            if ($this->rooms->lockActiveCinema($row['cinema_id']) === null) {
                throw $this->invalid('cinema_id', 'Rạp không tồn tại hoặc không còn hoạt động.');
            }
            $seatTypeId = $this->seats->lockActiveSeatTypeId(self::DEFAULT_SEAT_TYPE_CODE);
            if ($seatTypeId === null) {
                throw RoomException::of(
                    RoomException::SEAT_TYPE_UNAVAILABLE,
                    'Không có loại ghế "' . self::DEFAULT_SEAT_TYPE_CODE . '" đang hoạt động để sinh ghế.'
                );
            }

            // Ghi nhận TRƯỚC lời gọi DML vì execute() có thể đã gửi INSERT rồi mới ném lỗi.
            $dmlAttempted = true;
            try {
                $roomId = $this->rooms->insertAdmin(
                    $row['cinema_id'],
                    $row['code'],
                    $row['name'],
                    $row['row_count'],
                    $row['col_count']
                );
            } catch (PDOException $e) {
                throw $this->codeConflictOr($e, null);
            }

            $inserted = $this->seats->insertGrid($roomId, $seatTypeId, $row['row_count'], $row['col_count']);
            $counted = $this->seats->countByRoom($roomId);
            $written = $this->rooms->lockAdminById($roomId);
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
            if ($opened && $pdo->inTransaction()) {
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
            throw new \InvalidArgumentException('roomId phải là số nguyên dương.');
        }
        $this->assertToken($expectedUpdatedAt);
        $row = $this->normalizeUpdate($fields);

        $pdo = $this->database->pdo();
        $this->assertNoCallerTransaction($pdo, $roomId);
        $this->begin($pdo, $roomId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->rooms->lockAdminById($roomId);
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
                $affected = $this->rooms->updateAdminNames($roomId, $expectedUpdatedAt, $row['code'], $row['name']);
            } catch (PDOException $e) {
                throw $this->codeConflictOr($e, $roomId);
            }
            $newToken = $this->assertWritten($roomId, $affected, $expectedUpdatedAt, $current);

            $opened = false;
            $this->commitOrReport($pdo, $roomId, true);

            return ['outcome' => self::UPDATED, 'roomId' => $roomId, 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened && $pdo->inTransaction()) {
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
            throw new \InvalidArgumentException('roomId, action hoặc seatIds không hợp lệ.');
        }
        $this->assertToken($expectedUpdatedAt);
        $setType = $action === 'set_type';
        // `seat_type_code` bắt buộc với set_type và bị cấm với khóa/mở (controller đã chặn ⇒ 400).
        if (!$setType && $seatTypeCode !== null) {
            throw new \InvalidArgumentException('seat_type_code chỉ dùng với set_type.');
        }
        if ($setType && ($seatTypeCode === null || !in_array($seatTypeCode, self::ASSIGNABLE_SEAT_TYPE_CODES, true))) {
            throw $this->invalid('seat_type_code', 'seat_type_code phải là một trong: '
                . implode(', ', self::ASSIGNABLE_SEAT_TYPE_CODES) . '.');
        }
        // Trùng id ⇒ từ chối cả lô trước khi lấy PDO/mở transaction/khóa (cùng contract 422 seat_ids).
        if (count(array_unique($seatIds)) !== count($seatIds)) {
            throw $this->invalid('seat_ids', 'seat_ids phải là các ghế khác nhau thuộc phòng này.');
        }

        $pdo = $this->database->pdo();
        $this->assertNoCallerTransaction($pdo, $roomId);
        $this->begin($pdo, $roomId);

        $opened = true;
        $dmlAttempted = false;
        try {
            $current = $this->rooms->lockAdminById($roomId);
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
                $seatTypeId = $this->seats->lockActiveSeatTypeId((string) $seatTypeCode);
                if ($seatTypeId === null) {
                    throw RoomException::of(
                        RoomException::SEAT_TYPE_UNAVAILABLE,
                        "Loại ghế \"{$seatTypeCode}\" không còn hoạt động.",
                        ['room_id' => $roomId]
                    );
                }
            }
            $locked = $this->seats->lockByRoomAndIds($roomId, $seatIds);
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
                ? $this->seats->updateSeatType($roomId, $toChange, (int) $seatTypeId)
                : $this->seats->updateActive($roomId, $toChange, $targetActive === 1);
            if ($affected !== count($toChange)) {
                throw RoomException::of(
                    RoomException::INCONSISTENT_STATE,
                    "Phòng {$roomId}: đổi {$affected} ghế, cần đúng " . count($toChange) . '.',
                    ['room_id' => $roomId]
                );
            }
            $touched = $this->rooms->touchAdmin($roomId, $expectedUpdatedAt);
            $newToken = $this->assertWritten($roomId, $touched, $expectedUpdatedAt, $current);

            $opened = false;
            $this->commitOrReport($pdo, $roomId, true);

            return ['outcome' => self::UPDATED, 'roomId' => $roomId, 'changedCount' => count($toChange), 'updatedAt' => $newToken];
        } catch (Throwable $e) {
            if ($opened && $pdo->inTransaction()) {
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

        $written = $this->rooms->lockAdminById($roomId);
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
            throw new \InvalidArgumentException('expected_updated_at phải là DATETIME(6) UTC dạng Y-m-d H:i:s.uuuuuu.');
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

    private function assertNoCallerTransaction(PDO $pdo, ?int $roomId): void
    {
        if ($pdo->inTransaction()) {
            throw RoomException::of(
                RoomException::CALLER_TRANSACTION,
                'AdminRoomService sở hữu transaction nên không chạy được trong transaction của caller.',
                ['room_id' => $roomId]
            );
        }
    }

    private function begin(PDO $pdo, ?int $roomId): void
    {
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            if ($pdo->beginTransaction() !== true) {
                throw new PDOException('PDO::beginTransaction() returned false.');
            }
        } catch (Throwable $beginFailure) {
            if ($pdo->inTransaction()) {
                $this->rollbackOrReport($pdo, $beginFailure, $roomId, false);
            }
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
     * khi không ghi gì ⇒ dữ liệu chắc chắn không đổi.
     */
    private function commitOrReport(PDO $pdo, ?int $roomId, bool $hasWrites): void
    {
        try {
            if ($pdo->commit() !== true) {
                throw new PDOException('PDO::commit() returned false.');
            }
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

    private function rollbackOrReport(PDO $pdo, Throwable $original, ?int $roomId, bool $dmlAttempted): void
    {
        try {
            if ($pdo->rollBack() !== true) {
                throw new PDOException('PDO::rollBack() returned false.');
            }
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
