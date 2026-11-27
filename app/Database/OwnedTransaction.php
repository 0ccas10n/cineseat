<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Transaction do service quản trị tự sở hữu trên connection Laravel dùng chung với session (P6 Q-P6-3, r2 A3/C1).
 *
 * Không dùng `DB::transaction()` vì service phải phân biệt "commit chưa biết kết quả" với "chắc chắn
 * chưa ghi". Mọi đường lỗi trả connection về transaction level 0: rollback được thì rollback, còn
 * không (PDO đã đổi, DB đã tự rollback, commit/rollback lỗi) thì `disconnect()`, để câu ghi session
 * sau đó không rơi vào transaction treo và lần dùng sau mở kết nối mới. Lớp này chỉ ném lỗi gốc;
 * service tự đổi sang reason code của mình (C4: mỗi service một mapping).
 */
final class OwnedTransaction
{
    /** Caller đang có transaction, theo Laravel hoặc ngay trên PDO (BEGIN gọi thẳng PDO). */
    public static function callerHasTransaction(Connection $connection): bool
    {
        return $connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction();
    }

    /**
     * Mở đúng một transaction READ COMMITTED và trả PDO đã chạy `SET TRANSACTION`.
     *
     * Laravel có thể tự nối lại khi BEGIN gặp lỗi mất kết nối; khi đó transaction nằm trên PDO mới
     * không có READ COMMITTED, nên lệch PDO cũng là lỗi.
     *
     * @throws Throwable Lỗi gốc; connection đã bị ngắt và ở level 0.
     */
    public static function begin(Connection $connection): PDO
    {
        $pdo = $connection->getPdo();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $connection->beginTransaction();
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1 || !$pdo->inTransaction()) {
                throw new RuntimeException('BEGIN không mở đúng một transaction trên PDO đã đặt READ COMMITTED.');
            }
        } catch (Throwable $e) {
            // PDO nối lại có thể đang giữ BEGIN; đóng nó trước khi bỏ để không treo khóa tới lúc hủy object.
            foreach ([$pdo, $connection->getRawPdo()] as $candidate) {
                try {
                    if ($candidate instanceof PDO && $candidate->inTransaction()) {
                        $candidate->rollBack();
                    }
                } catch (Throwable) {
                    // Kết nối hỏng thì server tự rollback khi đóng.
                }
            }
            $connection->disconnect();
            throw $e;
        }

        return $pdo;
    }

    /**
     * Commit transaction mở bởi `begin()`. Lỗi ⇒ ngắt connection rồi ném lỗi gốc; caller quyết định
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
            $connection->disconnect();
            throw $e;
        }
    }

    /**
     * Đóng transaction sau lỗi, trước khi service ném lỗi đi tiếp.
     *
     * Trả `false` khi không còn gì để rollback (PDO đã đổi hoặc DB đã tự rollback, ví dụ deadlock):
     * connection bị ngắt, dữ liệu không đổi. Rollback lỗi ⇒ ngắt connection rồi ném lỗi rollback.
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
            $connection->disconnect();
            return false;
        }

        try {
            $connection->rollBack(0);
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Rollback không đóng transaction trên PDO.');
            }
        } catch (Throwable $e) {
            $connection->disconnect();
            throw $e;
        }

        return true;
    }
}
