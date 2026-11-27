<?php

declare(strict_types=1);

namespace App\Services\Outbox;

use App\Database\OwnedTransaction;
use App\Mail\BookingConfirmed;
use App\Services\BookingQueries;
use App\Services\ShowtimeQueries;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/** Kiểm payload job với đơn hiện tại và dựng email xác nhận (HTML và text). */
final class BookingConfirmedEmail
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $appUrl,
        private readonly string $appName,
        private readonly string $displayTimezone
    ) {
    }

    /**
     * @param array<string,mixed> $payload
     * @throws DomainException `payload_invalid`, `booking_mismatch` hoặc `render_failed`
     */
    public function build(int $bookingId, array $payload): BookingConfirmed
    {
        if (
            !is_string($payload['bookingCode'] ?? null)
            || !is_array($payload['tickets'] ?? null)
            || !array_key_exists('accessToken', $payload)
            || ($payload['accessToken'] !== null && !is_string($payload['accessToken']))
        ) {
            throw new DomainException('payload_invalid');
        }

        $bookings = new BookingQueries($this->connection);
        $booking = OwnedTransaction::read(static fn (): ?array => $bookings->find($bookingId));
        $hasAccessToken = $payload['accessToken'] !== null;
        if (
            $booking === null
            || $booking['public_code'] !== $payload['bookingCode']
            || $booking['status'] !== 'confirmed'
            || ($booking['user_id'] === null) !== $hasAccessToken
        ) {
            throw new DomainException('booking_mismatch');
        }

        [$showtime, $seats, $concessions] = OwnedTransaction::read(fn (): array => [
            (new ShowtimeQueries($this->connection))->adminDetail((int) $booking['showtime_id']),
            $bookings->itemsOf($bookingId),
            $bookings->concessionsOf($bookingId),
        ]);
        if ($showtime === null) {
            throw new DomainException('render_failed');
        }

        try {
            $appUrl = rtrim($this->appUrl, '/');
            $link = $hasAccessToken
                ? $appUrl . '/bookings/view#token=' . rawurlencode($payload['accessToken'])
                : $appUrl . '/account/bookings/show?code=' . rawurlencode($booking['public_code']);
            $startsAtLocal = (new DateTimeImmutable($showtime['starts_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($this->displayTimezone))->format('d/m/Y H:i');
            $mail = new BookingConfirmed($booking['customer_email'], $booking['customer_name'], [
                'customerName' => $booking['customer_name'],
                'bookingCode' => $booking['public_code'],
                'movieTitle' => $showtime['movie_title_snapshot'],
                'cinemaName' => $showtime['cinema_name'],
                'roomCode' => $showtime['room_code'],
                'startsAtLocal' => $startsAtLocal,
                'seats' => $seats,
                'concessions' => array_map(static fn (array $line): array => [
                    'name' => $line['name'],
                    'quantity' => $line['quantity'],
                    'lineTotalText' => self::formatVnd((int) $line['lineTotalVnd']),
                ], $concessions),
                'totalText' => self::formatVnd((int) $booking['total_vnd']),
                'link' => $link,
                'appName' => $this->appName,
            ], $this->appName);
            // Lỗi view phải lộ ở đây với mã riêng, không lẫn vào lỗi gửi mail; thân thư rỗng cũng không gửi.
            if ($mail->htmlBody() === '' || $mail->textBody() === '') {
                throw new RuntimeException('empty mail body');
            }

            return $mail;
        } catch (Throwable) {
            throw new DomainException('render_failed');
        }
    }

    private static function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.') . ' đ';
    }
}
