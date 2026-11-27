<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Chuyển một suất draft chưa có inventory sang cancelled. Khóa room → showtime, READ COMMITTED,
 * service sở hữu transaction; chạy trên connection Laravel được tiêm (P6 T9, `ShowtimeQueries`,
 * `OwnedTransaction`).
 */
final class ShowtimeCanceller
{
    public const CANCELLED = 'cancelled';
    public const ALREADY_CANCELLED = 'already_cancelled';

    private readonly ShowtimeQueries $queries;

    public function __construct(private readonly Connection $connection)
    {
        $this->queries = new ShowtimeQueries($connection);
    }

    /** @return array{outcome:string,showtimeId:int} */
    public function cancel(int $showtimeId): array
    {
        if ($showtimeId <= 0) {
            throw new InvalidArgumentException('showtimeId phải là số nguyên dương.');
        }

        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw CancelShowtimeException::of(
                CancelShowtimeException::CALLER_TRANSACTION,
                'ShowtimeCanceller sở hữu transaction nên không chạy được trong transaction của caller.',
                ['showtime_id' => $showtimeId]
            );
        }

        $pre = $this->queries->findRoomId($showtimeId);
        if ($pre === null) {
            throw CancelShowtimeException::of(
                CancelShowtimeException::NOT_FOUND,
                "Suất chiếu {$showtimeId} không tồn tại.",
                ['showtime_id' => $showtimeId]
            );
        }
        $initialRoomId = (int) $pre['room_id'];

        $pdo = $this->begin($showtimeId);

        $opened = true;
        $dmlAttempted = false;
        try {

            $room = $this->queries->lockRoom($initialRoomId);
            $showtime = $this->queries->lockShowtime($showtimeId);

            if ($showtime === null) {
                throw CancelShowtimeException::of(
                    CancelShowtimeException::NOT_FOUND,
                    "Suất chiếu {$showtimeId} không còn tồn tại khi đã khóa.",
                    ['showtime_id' => $showtimeId]
                );
            }

            if ($room === null || (int) $showtime['room_id'] !== $initialRoomId) {
                throw CancelShowtimeException::of(
                    CancelShowtimeException::ROOM_CHANGED,
                    "Suất {$showtimeId} đã đổi phòng trong lúc chuẩn bị hủy.",
                    [
                        'showtime_id' => $showtimeId,
                        'locked_room_id' => $initialRoomId,
                        'current_room_id' => (int) $showtime['room_id'],
                    ]
                );
            }

            $status = (string) $showtime['status'];
            if (!in_array($status, ['draft', 'cancelled'], true)) {
                throw CancelShowtimeException::of(
                    CancelShowtimeException::NOT_CANCELLABLE,
                    "Suất {$showtimeId} có trạng thái '{$status}', chỉ draft mới được hủy.",
                    ['showtime_id' => $showtimeId, 'status' => $status]
                );
            }

            $inventoryCount = $this->queries->countInventory($showtimeId);
            if ($inventoryCount > 0) {
                throw CancelShowtimeException::of(
                    CancelShowtimeException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} có trạng thái '{$status}' nhưng đã có {$inventoryCount} dòng inventory.",
                    ['showtime_id' => $showtimeId, 'status' => $status, 'inventory' => $inventoryCount]
                );
            }

            if ($status === 'cancelled') {
                $opened = false;
                $this->commitOrReportFailure($pdo, $showtimeId, false);

                return ['outcome' => self::ALREADY_CANCELLED, 'showtimeId' => $showtimeId];
            }

            // Ghi nhận TRƯỚC lời gọi DML vì execute() có thể đã gửi UPDATE rồi mới ném lỗi.
            $dmlAttempted = true;
            if ($this->queries->markCancelled($showtimeId) !== 1) {
                throw CancelShowtimeException::of(
                    CancelShowtimeException::INCONSISTENT_STATE,
                    "Suất {$showtimeId} không chuyển được chính xác một dòng từ draft sang cancelled.",
                    ['showtime_id' => $showtimeId, 'status' => $status]
                );
            }

            $opened = false;
            $this->commitOrReportFailure($pdo, $showtimeId, true);

            return ['outcome' => self::CANCELLED, 'showtimeId' => $showtimeId];
        } catch (Throwable $e) {
            if ($opened) {
                $this->rollbackOrReportFailure($pdo, $e, $showtimeId, $dmlAttempted);
            }

            throw $e;
        }
    }

    /**
     * Mở transaction. Lỗi BEGIN đi ra nguyên trạng như bản PDO cũ; BEGIN lỡ mở rồi không rollback được
     * ⇒ `ROLLBACK_FAILED` như mọi rollback hỏng của service này.
     */
    private function begin(int $showtimeId): PDO
    {
        try {
            return OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw CancelShowtimeException::of(
                CancelShowtimeException::ROLLBACK_FAILED,
                'Rollback hủy suất thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
                [
                    'showtime_id' => $showtimeId,
                    'dml_attempted' => false,
                    'rollback_error' => $cleanup->getPrevious()?->getMessage(),
                    'original_error' => $cleanup->original->getMessage(),
                ],
                $cleanup->getPrevious(),
                $cleanup->original
            );
        }
    }

    private function commitOrReportFailure(PDO $pdo, int $showtimeId, bool $hasWrites): void
    {
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $commitFailure) {
            throw CancelShowtimeException::of(
                $hasWrites
                    ? CancelShowtimeException::COMMIT_OUTCOME_UNKNOWN
                    : CancelShowtimeException::TRANSACTION_CLOSE_FAILED,
                $hasWrites
                    ? "Commit hủy suất {$showtimeId} không xác nhận được; chưa biết suất đã cancelled hay chưa. "
                        . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.'
                    : "Không đóng được transaction replay của suất {$showtimeId}. Không có DML nên dữ liệu không đổi; "
                        . 'KHÔNG dùng lại connection này.',
                [
                    'showtime_id' => $showtimeId,
                    'has_writes' => $hasWrites,
                    'data_unchanged' => !$hasWrites,
                    'commit_error' => $commitFailure->getMessage(),
                ],
                $commitFailure
            );
        }
    }

    private function rollbackOrReportFailure(
        PDO $pdo,
        Throwable $original,
        int $showtimeId,
        bool $dmlAttempted
    ): void {
        try {
            // DB đã tự rollback (vd deadlock) ⇒ chỉ bỏ connection, lỗi gốc đi tiếp.
            OwnedTransaction::rollBack($this->connection, $pdo);
        } catch (Throwable $rollbackFailure) {
            throw CancelShowtimeException::of(
                CancelShowtimeException::ROLLBACK_FAILED,
                'Rollback hủy suất thất bại. Commit chưa được gọi; loại bỏ connection và kiểm tra bằng connection khác.',
                [
                    'showtime_id' => $showtimeId,
                    'dml_attempted' => $dmlAttempted,
                    'rollback_error' => $rollbackFailure->getMessage(),
                    'original_error' => $original->getMessage(),
                ],
                $rollbackFailure,
                $original
            );
        }
    }
}
