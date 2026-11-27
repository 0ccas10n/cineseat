<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Queue\Jobs\DatabaseJob;

/** Job của `DurableDatabaseQueue`. */
final class DurableDatabaseJob extends DatabaseJob
{
    /**
     * Xóa khỏi `jobs` và ghi `failed_jobs` trong cùng transaction (hai bảng cùng connection, xem
     * config/queue.php): lỗi ghi hoặc worker chết giữa chừng thì job còn trong hàng. Bản của framework commit
     * lệnh xóa trước rồi mới ghi.
     */
    public function fail($e = null)
    {
        $this->database->getDatabase()->transaction(function () use ($e): void {
            parent::fail($e);
        });
    }
}
