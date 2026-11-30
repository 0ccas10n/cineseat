<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Database\OwnedTransaction;
use Throwable;

/** Transaction ghi dùng chung của giá vé và bắp nước. Class dùng trait giữ `$this->connection`. */
trait OwnsCatalogTransaction
{
    /**
     * Một transaction READ COMMITTED; lỗi trước COMMIT thì rollback, lỗi ở COMMIT thì chưa biết đã lưu.
     *
     * @param callable():int $work
     */
    private function write(callable $work): int
    {
        $pdo = OwnedTransaction::begin($this->connection);
        try {
            $result = $work();
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            OwnedTransaction::rollBack($this->connection, $pdo);
            throw $e;
        }
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable) {
            throw AdminCatalogException::of(AdminCatalogException::COMMIT_UNKNOWN);
        }

        return $result;
    }
}
