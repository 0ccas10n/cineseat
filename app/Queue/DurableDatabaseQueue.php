<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJobRecord;

/**
 * Hàng đợi `database` không bỏ job chưa xử lý. Lỗi khi giữ job (kể cả mất ACK commit) chỉ ném cho worker, job
 * được lấy lại sau `retry_after`; bản của framework đánh job đó thất bại ngay dù còn lượt.
 *
 * shortcut: lượt thử vẫn tính lúc giữ job như framework, nên mất ACK đúng lượt giữ cuối đưa job vào
 * `failed_jobs` mà chưa gửi lượt đó (còn `queue:retry`); tách lượt gửi khỏi lượt giữ nếu cần chặt hơn.
 *
 * shortcut: bỏ luôn đường framework loại job hỏng không giữ được, job như vậy sẽ chặn đầu hàng; thêm lại khi có
 * loại job nhận payload từ ngoài.
 */
final class DurableDatabaseQueue extends DatabaseQueue
{
    public function pop($queue = null)
    {
        $queue = $this->getQueue($queue);

        return $this->database->transaction(function () use ($queue): ?DurableDatabaseJob {
            $record = $this->getNextAvailableJob($queue);

            return $record === null ? null : $this->marshalJob($queue, $record);
        });
    }

    /**
     * @param string $queue
     * @param DatabaseJobRecord $job
     */
    protected function marshalJob($queue, $job): DurableDatabaseJob
    {
        return new DurableDatabaseJob(
            $this->container,
            $this,
            $this->markJobAsReserved($job),
            $this->connectionName,
            $queue
        );
    }
}
