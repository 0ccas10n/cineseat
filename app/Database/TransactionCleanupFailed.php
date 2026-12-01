<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;
use Throwable;

/**
 * BEGIN lỗi sau khi đã lỡ mở transaction, và rollback dọn dẹp cũng lỗi. `getPrevious()` là lỗi rollback,
 * `$original` là lỗi BEGIN; service đổi sang reason "rollback thất bại" của mình như bản PDO cũ.
 */
final class TransactionCleanupFailed extends RuntimeException
{
    public function __construct(public readonly Throwable $original, Throwable $rollbackFailure)
    {
        parent::__construct('Không rollback được transaction sau lỗi BEGIN: ' . $rollbackFailure->getMessage(), 0, $rollbackFailure);
    }
}
