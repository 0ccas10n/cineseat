<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

final class GuardedTransaction
{
    public static function open(Connection $connection, Closure $verify): PDO
    {
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new LogicException('Connection hoặc PDO đã có transaction');
        }

        $verify($pdo);
        $connection->setReconnector(fn () => throw new LogicException('reconnect bị chặn trong model test'));

        try {
            $connection->beginTransaction();
            if ($connection->getPdo() !== $pdo || !$pdo->inTransaction() || $connection->transactionLevel() !== 1) {
                throw new LogicException('BEGIN không mở đúng một transaction trên PDO đã xác minh');
            }
        } catch (Throwable $beginError) {
            try {
                self::close($connection, $pdo);
            } catch (Throwable $cleanupError) {
                throw new RuntimeException(
                    'lỗi BEGIN: ' . $beginError->getMessage() . ' | lỗi dọn: ' . $cleanupError->getMessage(),
                    0,
                    $beginError,
                );
            }

            throw $beginError;
        }

        return $pdo;
    }

    public static function close(Connection $connection, PDO $pdo): void
    {
        $issues = [];
        if ($connection->transactionLevel() > 0 && $connection->getRawPdo() === $pdo) {
            try {
                $connection->rollBack(0);
            } catch (Throwable $error) {
                $issues[] = 'lỗi rollback Laravel: ' . $error->getMessage();
            }
        }

        try {
            if ($pdo->inTransaction()) {
                $issues[] = 'transaction trên PDO sở hữu cần rollback trực tiếp';
                if (!$pdo->rollBack()) {
                    $issues[] = 'rollback trực tiếp trả về false';
                }
            }
        } catch (Throwable $error) {
            $issues[] = 'lỗi kiểm hoặc rollback PDO: ' . $error->getMessage();
        }

        if ($connection->getRawPdo() !== $pdo) {
            $issues[] = 'connection đã đổi PDO';
        }
        if ($connection->transactionLevel() !== 0) {
            $issues[] = 'transaction level của Laravel khác 0';
        }

        try {
            $inTransaction = $pdo->inTransaction();
        } catch (Throwable $error) {
            $issues[] = 'không xác nhận được trạng thái PDO: ' . $error->getMessage();
            throw new RuntimeException('cleanup failed: ' . implode(' | ', $issues), 0, $error);
        }

        if ($inTransaction) {
            $issues[] = 'PDO vẫn giữ transaction';
            throw new RuntimeException('cleanup failed: ' . implode(' | ', $issues));
        }
        if ($issues !== []) {
            throw new LogicException(implode(' | ', $issues));
        }
    }
}
