<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Transaction do service quản trị tự sở hữu trên connection Laravel dùng chung với session (P6 Q-P6-3, r2 A3/C1).
 *
 * Không dùng `DB::transaction()` vì service phải phân biệt "commit chưa biết kết quả" với "chắc chắn
 * chưa ghi". Mọi đường lỗi trả connection về transaction level 0: rollback được thì rollback, còn
 * không (PDO đã đổi, DB đã tự rollback, commit/rollback lỗi) thì bỏ connection, để câu ghi session
 * sau đó chạy trên kết nối mới ngoài transaction. Lớp này chỉ ném lỗi gốc (hoặc
 * `TransactionCleanupFailed`); service tự đổi sang reason code của mình (C4: mỗi service một mapping).
 */
final class OwnedTransaction
{
    /**
     * QueryException của Laravel chèn SQL và binding (token, mã công khai) vào message, mà service chép
     * message vào lỗi nghiệp vụ và context: trả lỗi driver bên trong như bản PDO trước đây.
     */
    public static function driverError(Throwable $error): Throwable
    {
        return $error instanceof QueryException ? ($error->getPrevious() ?? $error) : $error;
    }

    /**
     * Chạy câu đọc ngoài transaction của service; lỗi truy vấn ra khỏi service là lỗi driver như
     * `driverError()`.
     *
     * @template T
     * @param callable():T $query
     * @return T
     */
    public static function read(callable $query): mixed
    {
        try {
            return $query();
        } catch (QueryException $e) {
            throw self::driverError($e);
        }
    }

    /**
     * Chạy các câu đọc của một trang trên cùng một ảnh chụp, để dữ liệu khớp nhau khi có ghi xen giữa. Không
     * khóa hàng nào; lỗi truy vấn ra ngoài là lỗi driver như `driverError()`.
     *
     * @template T
     * @param callable():T $query
     * @return T
     */
    public static function snapshot(Connection $connection, callable $query): mixed
    {
        $pdo = self::begin($connection, true);
        try {
            $result = $query();
        } catch (Throwable $e) {
            $e = self::driverError($e);
            self::rollBack($connection, $pdo);
            throw $e;
        }
        // COMMIT lỗi thì `commit()` bỏ kết nối rồi ném: không để câu ghi sau rơi vào transaction đọc.
        self::commit($connection, $pdo);

        return $result;
    }

    /** Caller đang có transaction, theo Laravel hoặc ngay trên PDO (BEGIN gọi thẳng PDO). */
    public static function callerHasTransaction(Connection $connection): bool
    {
        if ($connection->transactionLevel() > 0) {
            return true;
        }
        // Connection đã bị bỏ ở lần lỗi trước: nối lại như mọi câu lệnh Laravel khác.
        $connection->reconnectIfMissingConnection();

        return $connection->getPdo()->inTransaction();
    }

    /**
     * Mở đúng một transaction READ COMMITTED và trả PDO đã chạy `SET TRANSACTION`.
     *
     * Laravel có thể tự nối lại khi BEGIN gặp lỗi mất kết nối; khi đó transaction nằm trên PDO mới
     * không có READ COMMITTED, nên lệch PDO cũng là lỗi.
     *
     * @throws TransactionCleanupFailed BEGIN lỗi và không rollback được transaction đã lỡ mở.
     * @throws Throwable Lỗi gốc; connection đã bị bỏ và ở level 0.
     */
    public static function begin(Connection $connection, bool $snapshot = false): PDO
    {
        $connection->reconnectIfMissingConnection();
        $pdo = $connection->getPdo();
        try {
            // `$snapshot`: mọi câu đọc thường trong transaction thấy cùng một thời điểm.
            $pdo->exec($snapshot
                ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
                : 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $connection->beginTransaction();
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1 || !$pdo->inTransaction()) {
                throw new RuntimeException('BEGIN không mở đúng một transaction trên PDO đã đặt isolation.');
            }
        } catch (Throwable $e) {
            $cleanup = self::drop($connection, $pdo);
            if ($cleanup !== null) {
                throw new TransactionCleanupFailed($e, $cleanup);
            }
            throw $e;
        }

        return $pdo;
    }

    /**
     * Commit transaction mở bởi `begin()`. Lỗi ⇒ bỏ connection rồi ném lỗi gốc; caller quyết định
     * đây là "chưa biết đã lưu" hay "chắc chắn không đổi".
     *
     * @throws Throwable
     */
    public static function commit(Connection $connection, PDO $pdo): void
    {
        try {
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1) {
                throw new RuntimeException('Connection không còn giữ transaction đã mở trước khi commit.');
            }
            $connection->commit();
        } catch (Throwable $e) {
            self::drop($connection, $pdo);
            throw $e;
        }
    }

    /**
     * Đóng transaction sau lỗi, trước khi service ném lỗi đi tiếp.
     *
     * Trả `false` khi không còn gì để rollback (PDO đã đổi hoặc DB đã tự rollback, ví dụ deadlock):
     * connection bị bỏ, dữ liệu không đổi. Rollback lỗi (kể cả rollback dọn PDO lệch) ⇒ bỏ connection
     * rồi ném lỗi rollback. `PDO::rollBack()` trả `false` không được kiểm (Q-P6-4: Laravel ép
     * ERRMODE_EXCEPTION).
     *
     * @throws Throwable
     */
    public static function rollBack(Connection $connection, PDO $pdo): bool
    {
        try {
            $open = $connection->getRawPdo() === $pdo && $pdo->inTransaction();
        } catch (Throwable) {
            $open = false;
        }
        if (!$open) {
            $failure = self::drop($connection, $pdo);
            if ($failure !== null) {
                throw $failure;
            }
            return false;
        }

        try {
            $connection->rollBack(0);
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Rollback không đóng transaction trên PDO.');
            }
        } catch (Throwable $e) {
            self::drop($connection, $pdo);
            throw $e;
        }

        return true;
    }

    /**
     * Bỏ connection: rollback transaction còn mở trên PDO của service và PDO hiện tại của connection
     * (có thể là PDO Laravel vừa nối lại), rồi ngắt. Callback rollback của Laravel ném lỗi cũng không
     * được giữ connection ở level khác 0 hay che lỗi gốc. Trả lỗi rollback đầu tiên nếu có.
     * shortcut: callback `afterRollBack` ném lỗi để lại bản ghi trong transaction manager dùng chung
     * (Laravel không có API dọn) và sẽ chạy lại ở lần rollback sau; app chưa đăng ký callback nào,
     * cần xử lý khi bắt đầu dùng `afterRollBack`.
     */
    private static function drop(Connection $connection, PDO $pdo): ?Throwable
    {
        $current = $connection->getRawPdo();
        $failure = null;
        foreach ($current instanceof PDO && $current !== $pdo ? [$pdo, $current] : [$pdo] as $candidate) {
            try {
                if ($candidate->inTransaction()) {
                    $candidate->rollBack();
                }
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        try {
            $connection->disconnect();
        } catch (Throwable) {
            // Callback afterRollBack lỗi: không thay lỗi gốc của service.
        } finally {
            $connection->setPdo(null)->setReadPdo(null)->setDirectPdo(null);
        }

        return $failure;
    }
}
