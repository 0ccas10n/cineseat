<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;
use App\Services\Crypto\TokenVault;
use DateTimeImmutable;

/**
 * Phát token xem đơn cho khách lúc confirm (M2b) — CHỈ đơn `user_id IS NULL` (guest); đơn đã
 * đăng nhập xem qua `/account/bookings/show?code=` (M5), không cần token này.
 */
final class BookingAccessTokenIssuer
{
    private readonly PaymentRecordQueries $records;

    public function __construct(
        Connection $connection,
        private readonly TokenVault $tokenVault
    ) {
        $this->records = new PaymentRecordQueries($connection);
    }

    /**
     * Nhận `$booking` đã khóa sẵn (đọc 1 lần ở `PaymentService::applyVerified`) thay vì tự
     * `SELECT user_id` lại theo id (D4, plan M2b).
     *
     * @param array<string,mixed> $booking
     */
    public function issueForConfirmedBooking(array $booking, DateTimeImmutable $expiresAt, string $now): ?string
    {
        if ($booking['user_id'] !== null) {
            return null;
        }

        $token = $this->tokenVault->newToken();
        $this->records->insertAccessToken([
            'bookingId' => (int) $booking['id'],
            'tokenHash' => $token['hash'],
            'expiresAt' => $expiresAt->format('Y-m-d H:i:s.u'),
            'now' => $now,
        ]);

        return $token['raw'];
    }
}
