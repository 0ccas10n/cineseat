<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Services\Crypto\TokenVault;
use App\Services\Payment\BookingAccessTokenIssuer;
use App\Services\Payment\BookingMailQueue;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;

/**
 * Gửi lại mail xác nhận cho đơn ĐÃ thanh toán (admin bấm ở trang "Đơn vé").
 *
 * Khác `FailedMailService::retry` (đưa payload cũ về hàng đợi): mail cũ đã gửi xong nên payload và raw token không
 * còn, vì vậy ở đây đơn khách vãng lai được phát token xem đơn MỚI (token cũ vẫn dùng được), đơn có tài khoản chỉ
 * cần link `/account/bookings/show`. Job đi qua đúng đường `SendBookingConfirmedMail` nên raw token chỉ rời service
 * ở dạng mã hóa.
 *
 * shortcut: không giới hạn tần suất và không ghi audit (giống `FailedMailService`), chỉ admin có `outbox.resend`
 * gọi được; cần khi có nhiều admin hoặc bị lạm dụng thì thêm cột/bảng lưu lần gửi gần nhất.
 */
final class BookingMailResendService
{
    use OwnsAdminTransaction;

    public function __construct(
        private readonly Connection $connection,
        private readonly TokenVault $vault
    ) {
    }

    /** @throws AdminWriteException không có đơn, hoặc đơn chưa ở trạng thái `confirmed` */
    public function resend(string $publicCode): void
    {
        $this->write(function () use ($publicCode): int {
            $booking = $this->connection->table('bookings')->where('public_code', $publicCode)->lockForUpdate()
                ->first(['id', 'user_id', 'status', 'showtime_id']);
            if ($booking === null) {
                throw AdminWriteException::of(AdminWriteException::BOOKING_NOT_FOUND);
            }
            if ($booking->status !== 'confirmed') {
                throw AdminWriteException::of(AdminWriteException::BOOKING_NOT_CONFIRMED);
            }

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $endsAt = (string) $this->connection->table('showtimes')->where('id', $booking->showtime_id)->value('ends_at');
            // Hết hạn như lúc xác nhận (24 giờ sau suất chiếu), nhưng tối thiểu 24 giờ từ bây giờ để link gửi lại dùng được.
            $expiresAt = max(
                (new DateTimeImmutable($endsAt, new DateTimeZone('UTC')))->modify('+24 hours'),
                $now->modify('+24 hours')
            );
            $accessToken = (new BookingAccessTokenIssuer($this->connection, $this->vault))->issueForConfirmedBooking(
                ['id' => (int) $booking->id, 'user_id' => $booking->user_id],
                $expiresAt,
                $now->format('Y-m-d H:i:s.u')
            );

            // JsonException (không xảy ra với chuỗi hợp lệ) rollback transaction và thành 503 ở controller.
            $json = json_encode([
                'bookingCode' => $publicCode,
                'tickets' => [],
                'accessToken' => $accessToken,
            ], JSON_THROW_ON_ERROR);
            ['ciphertext' => $ciphertext, 'keyId' => $keyId] = $this->vault->encrypt($json);
            (new BookingMailQueue($this->connection))->push((int) $booking->id, $ciphertext, $keyId);

            return 1;
        });
    }
}
