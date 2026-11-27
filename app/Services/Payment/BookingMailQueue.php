<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Jobs\SendBookingConfirmedMail;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;

/**
 * Đẩy job email xác nhận vào hàng `database` trên **đúng connection của caller**, nên job nằm trong
 * transaction confirm: rollback thì không có job, commit thì có đúng một (E7).
 *
 * Dựng `DatabaseQueue` tại chỗ thay vì lấy từ queue manager: manager dùng connection mặc định (có thể khác
 * connection của service) và không có trong CLI không boot Laravel (`bin/reconcile-payments.php`).
 */
final class BookingMailQueue
{
    /** Khớp `config/queue.php`; `retry_after` bằng lease 120 s của outbox cũ. */
    public const TABLE = 'jobs';
    public const RETRY_AFTER_SECONDS = 120;

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @param string $ciphertext payload đã mã hóa bằng TokenVault (nhị phân); job mang bản base64 */
    public function push(int $bookingId, string $ciphertext, string $keyId): void
    {
        $queue = new DatabaseQueue($this->connection, self::TABLE, 'default', self::RETRY_AFTER_SECONDS, false);
        $queue->setContainer(Container::getInstance());
        $queue->setConnectionName('database');
        $queue->push(new SendBookingConfirmedMail($bookingId, base64_encode($ciphertext), $keyId));
    }
}
