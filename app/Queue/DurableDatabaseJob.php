<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\ManuallyFailedException;

/** Job của `DurableDatabaseQueue`. */
final class DurableDatabaseJob extends DatabaseJob
{
    /**
     * Xóa khỏi `jobs` rồi ghi `failed_jobs` trong cùng transaction (hai bảng cùng connection, xem
     * config/queue.php): lỗi hoặc worker chết giữa chừng thì job còn trong hàng. Bản của framework commit lệnh
     * xóa trước, và phát `JobFailed` cả khi xóa lỗi (sau deadlock sẽ ghi `failed_jobs` ngoài transaction).
     * Job của app không thuộc batch nên bỏ phần rollback batch.
     */
    public function fail($e = null)
    {
        $this->markAsFailed();
        if ($this->isDeleted()) {
            return;
        }
        $connection = $this->database->getDatabase();
        // Job quá giờ có thể còn transaction dở: đóng nó trước, không lồng việc chuyển trạng thái vào trong.
        if ($this->shouldRollBackDatabaseTransaction($e)) {
            $connection->rollBack(0);
        }
        $connection->transaction(function () use ($e): void {
            $this->delete();
            $this->failed($e);
            $this->resolve(Dispatcher::class)->dispatch(new JobFailed(
                $this->connectionName,
                $this,
                $e ?: new ManuallyFailedException()
            ));
        });
    }
}
