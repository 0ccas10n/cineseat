<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Core\Database;
use App\Legacy\Models\BookingAccessToken;
use App\Services\Crypto\TokenVault;
use DateTimeImmutable;

/**
 * Phát token xem đơn cho khách lúc confirm (M2b) — CHỈ đơn `user_id IS NULL` (guest); đơn đã
 * đăng nhập xem qua `/account/bookings/show?code=` (M5), không cần token này.
 *
 * Nhận `Database` ở constructor (D4, plan M2b) — không nhận `PDO $tx` riêng.
 */
final class BookingAccessTokenIssuer
{
    private readonly BookingAccessToken $tokens;

    public function __construct(
        Database $database,
        private readonly TokenVault $tokenVault
    ) {
        $this->tokens = new BookingAccessToken($database);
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
        $this->tokens->insert([
            'bookingId' => (int) $booking['id'],
            'tokenHash' => $token['hash'],
            'expiresAt' => $expiresAt->format('Y-m-d H:i:s.u'),
            'now' => $now,
        ]);

        return $token['raw'];
    }
}
