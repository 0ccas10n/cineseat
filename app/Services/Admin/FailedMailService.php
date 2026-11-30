<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Database\OwnedTransaction;
use App\Exceptions\BookingMailFailed;
use App\Jobs\SendBookingConfirmedMail;
use App\Services\Payment\BookingMailQueue;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Mail xác nhận đơn đã vào `failed_jobs` (M7 D16). Chỉ trả mã đơn, giờ và mã lý do: payload mang ciphertext
 * chứa token, còn cột `exception` có thể chép chuỗi lỗi lạ.
 *
 * Gửi lại đưa **đúng payload cũ** về hàng `jobs` và xóa dòng lỗi trong một transaction giữ khóa dòng đó, nên
 * token không đổi và hai người bấm cùng lúc chỉ ra một job. Mail đã đi thì job đã bị xóa, không có ở đây.
 *
 * shortcut: gửi là at-least-once; lỗi xảy ra sau khi máy chủ mail đã nhận thư (mất kết nối, quá giờ, không xóa
 * được job) thì gửi lại sẽ ra thư thứ hai, trang chỉ cảnh báo. Muốn chặn cần lưu trạng thái giao thư (migration).
 */
final class FailedMailService
{
    use OwnsAdminTransaction;

    private const TABLE = 'failed_jobs';
    /** Handler của job thường trong hàng đợi Laravel; payload của app không dùng handler khác. */
    private const HANDLER = 'Illuminate\\Queue\\CallQueuedHandler@call';
    /** Mã được trả ra; chuỗi khác trong cột `exception` thành `unknown`. */
    private const REASONS = [
        BookingMailFailed::DECRYPT_FAILED, BookingMailFailed::PAYLOAD_INVALID, BookingMailFailed::BOOKING_MISMATCH,
        BookingMailFailed::RENDER_FAILED, BookingMailFailed::STORAGE_FAILURE, BookingMailFailed::MAIL_CONFIG,
        BookingMailFailed::MAIL_REJECTED, BookingMailFailed::MAIL_TRANSPORT,
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{items:list<array{uuid:string,booking_code:?string,reason:string,retryable:bool,failed_at:string}>,
     *     has_more:bool} mới trước
     */
    public function page(int $page, int $perPage): array
    {
        return OwnedTransaction::read(function () use ($page, $perPage): array {
            $rows = $this->connection->table(self::TABLE)->orderByDesc('id')
                ->offset(($page - 1) * $perPage)->limit($perPage + 1)
                ->get(['uuid', 'payload', 'exception', 'failed_at'])->all();
            $hasMore = count($rows) > $perPage;
            $rows = array_slice($rows, 0, $perPage);
            $bookingIds = array_map(fn (object $row): ?int => $this->bookingId((string) $row->payload), $rows);
            $codes = $this->connection->table('bookings')->whereIn('id', array_filter($bookingIds))
                ->pluck('public_code', 'id');

            return [
                'items' => array_map(function (object $row, ?int $bookingId) use ($codes): array {
                    return [
                        'uuid' => (string) $row->uuid,
                        'booking_code' => $bookingId === null ? null : ($codes[$bookingId] ?? null),
                        'reason' => $bookingId === null ? 'unreadable' : $this->reason((string) $row->exception),
                        'retryable' => $bookingId !== null,
                        'failed_at' => (string) $row->failed_at,
                    ];
                }, $rows, $bookingIds),
                'has_more' => $hasMore,
            ];
        });
    }

    /** @throws AdminWriteException không có dòng đó, hoặc không phải job mail đọc được */
    public function retry(string $uuid): void
    {
        $this->write(function () use ($uuid): int {
            $row = $this->connection->table(self::TABLE)->where('uuid', $uuid)->lockForUpdate()
                ->first(['id', 'queue', 'payload']);
            if ($row === null) {
                throw AdminWriteException::of(AdminWriteException::FAILED_MAIL_NOT_FOUND);
            }
            $payload = (string) $row->payload;
            if ($this->bookingId($payload) === null) {
                throw AdminWriteException::of(AdminWriteException::FAILED_MAIL_UNREADABLE);
            }
            // Cùng connection với dòng lỗi nên đẩy job và xóa dòng lỗi cùng commit; lượt thử đếm lại từ 0.
            $queue = new DatabaseQueue($this->connection, BookingMailQueue::TABLE, 'default',
                BookingMailQueue::RETRY_AFTER_SECONDS, false);
            $queue->setContainer(Container::getInstance());
            $queue->setConnectionName('database');
            $queue->pushRaw($payload, (string) $row->queue);

            return $this->connection->table(self::TABLE)->where('id', $row->id)->delete();
        });
    }

    /** Đơn của job mail trong payload; null khi payload không đọc được hoặc không phải job mail của app. */
    private function bookingId(string $payload): ?int
    {
        $data = json_decode($payload, true);
        $name = $data['data']['commandName'] ?? null;
        $command = $data['data']['command'] ?? null;
        if (($data['job'] ?? null) !== self::HANDLER || $name !== SendBookingConfirmedMail::class
            || !is_string($command)) {
            return null;
        }
        // Worker giải tuần tự không giới hạn lớp, kể cả phần job dựng lại sẽ bỏ qua. Chuỗi hợp lệ chỉ có đúng một
        // đối tượng là job (các trường khác là số, base64 và mã khóa).
        if (preg_match_all('/[OCE]:\+?\d+:"/', $command) !== 1) {
            return null;
        }
        try {
            // Chỉ dựng đúng lớp job mail; lớp khác trong chuỗi thành đối tượng không hoàn chỉnh, không chạy code.
            $job = @unserialize($command, ['allowed_classes' => [SendBookingConfirmedMail::class]]);
            if (!$job instanceof SendBookingConfirmedMail) {
                return null;
            }
            // Thuộc tính chưa khởi tạo không có trong mảng. Worker chạy middleware và chuỗi job ghi trong payload,
            // nên mảng phải rỗng như job mà `BookingMailQueue` đẩy.
            $state = (array) $job;
            foreach ($state as $value) {
                if ($value !== null && $value !== [] && !is_scalar($value)) {
                    return null;
                }
            }
            $bookingId = $state['bookingId'] ?? null;
            foreach (['payload', 'keyId'] as $field) {
                if (!is_string($state[$field] ?? null) || $state[$field] === '') {
                    return null;
                }
            }

            return is_int($bookingId) && $bookingId > 0 ? $bookingId : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function reason(string $exception): string
    {
        $head = strtok($exception, "\n") ?: '';
        if (preg_match('/\A' . preg_quote(BookingMailFailed::class, '/') . ': booking mail ([a-z_]+)/', $head, $found) === 1
            && in_array($found[1], self::REASONS, true)) {
            return $found[1];
        }
        if (str_starts_with($head, MaxAttemptsExceededException::class . ':')) {
            return 'max_attempts';
        }

        return str_starts_with($head, TimeoutExceededException::class . ':') ? 'timeout' : 'unknown';
    }
}
