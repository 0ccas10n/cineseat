<?php

declare(strict_types=1);

namespace App\Services\Outbox;

use App\Contracts\Mail\MailMessage;
use App\Core\Database;
use App\Core\View;
use App\Legacy\Models\Booking;
use App\Legacy\Models\BookingConcession;
use App\Legacy\Models\BookingItem;
use App\Legacy\Models\Showtime;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;

final class BookingConfirmedEmail
{
    public function __construct(
        private readonly Database $database,
        private readonly string $appUrl,
        private readonly string $appName,
        private readonly string $displayTimezone
    ) {
    }

    /** @param array<string,mixed> $payload */
    public function build(int $bookingId, array $payload): MailMessage
    {
        if (
            !is_string($payload['bookingCode'] ?? null)
            || !is_array($payload['tickets'] ?? null)
            || !array_key_exists('accessToken', $payload)
            || ($payload['accessToken'] !== null && !is_string($payload['accessToken']))
        ) {
            throw new DomainException('payload_invalid');
        }

        $booking = (new Booking($this->database))->findById($bookingId);
        $hasAccessToken = $payload['accessToken'] !== null;
        if (
            $booking === null
            || $booking['public_code'] !== $payload['bookingCode']
            || $booking['status'] !== 'confirmed'
            || ($booking['user_id'] === null) !== $hasAccessToken
        ) {
            throw new DomainException('booking_mismatch');
        }

        $showtime = (new Showtime($this->database))->findAdminById((int) $booking['showtime_id']);
        if ($showtime === null) {
            throw new DomainException('render_failed');
        }
        $seats = (new BookingItem($this->database))->findByBooking($bookingId);
        $concessions = (new BookingConcession($this->database))->findByBooking($bookingId);

        try {
            $appUrl = rtrim($this->appUrl, '/');
            $link = $hasAccessToken
                ? $appUrl . '/bookings/view#token=' . rawurlencode($payload['accessToken'])
                : $appUrl . '/account/bookings/show?code=' . rawurlencode($booking['public_code']);
            $startsAtLocal = (new DateTimeImmutable($showtime['starts_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($this->displayTimezone))->format('d/m/Y H:i');

            $data = [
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
                    'lineTotalText' => self::formatVnd($line['lineTotalVnd']),
                ], $concessions),
                'totalText' => self::formatVnd((int) $booking['total_vnd']),
                'link' => $link,
                'appName' => $this->appName,
            ];
            $view = (new View())->setLayout('');

            return new MailMessage(
                $booking['customer_email'],
                $booking['customer_name'],
                'Xác nhận đặt vé - ' . $this->appName,
                $view->render('emails/booking_confirmed_html', $data),
                $view->render('emails/booking_confirmed_text', $data)
            );
        } catch (Throwable) {
            throw new DomainException('render_failed');
        }
    }

    private static function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.') . ' đ';
    }
}
