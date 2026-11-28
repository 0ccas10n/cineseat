<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use App\Database\OwnedTransaction;
use App\Services\BookingQueries;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Payment\PaymentRecordQueries;
use App\Services\ShowtimeQueries;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use UnexpectedValueException;

/** Dựng dữ liệu hiển thị cho đơn mà caller đã xác minh quyền đọc. */
final class BookingTicketReadService
{
    public const BOOKING_STATUS_LABELS = [
        'pending_payment' => 'Chờ thanh toán',
        'confirmed' => 'Đã xác nhận',
        'expired' => 'Hết hạn thanh toán',
        'cancelled' => 'Đã hủy',
    ];

    private const TICKET_STATE_LABELS = [
        'issued' => 'Chưa sử dụng',
        'checked_in' => 'Đã check-in',
        'void' => 'Đã hủy',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly ?TokenVault $vault,
        private readonly TicketQrRenderer $renderer,
        private readonly string $displayTimezone
    ) {
    }

    /** @param array<string,mixed> $booking */
    public function forBooking(array $booking): array
    {
        return OwnedTransaction::read(fn (): array => $this->describe($booking));
    }

    /** @param array<string,mixed> $booking */
    private function describe(array $booking): array
    {
        $id = (int) $booking['id'];
        $showtime = (new ShowtimeQueries($this->connection))->adminDetail((int) $booking['showtime_id']);
        if ($showtime === null) {
            throw new UnexpectedValueException('Không tìm thấy suất của đơn.');
        }

        $lines = new BookingQueries($this->connection);
        $seats = $lines->itemsOf($id);
        $concessions = $lines->concessionsOf($id);
        $status = $booking['status'];

        return [
            'code' => $booking['public_code'],
            'status' => $status,
            'statusLabel' => self::BOOKING_STATUS_LABELS[$status],
            'createdAtLocal' => self::formatLocalTime($booking['created_at'], $this->displayTimezone),
            'customerName' => $booking['customer_name'],
            'movieTitle' => $showtime['movie_title_snapshot'],
            'cinemaName' => $showtime['cinema_name'],
            'roomCode' => $showtime['room_code'],
            'startsAtLocal' => self::formatLocalTime($showtime['starts_at'], $this->displayTimezone),
            'seats' => array_map(static fn (array $seat): array => [
                'seatCode' => $seat['seatCode'],
                'seatType' => $seat['seatType'],
                'priceText' => self::formatVnd($seat['priceVnd']),
            ], $seats),
            'concessions' => array_map(static fn (array $line): array => [
                'name' => $line['name'],
                'quantity' => $line['quantity'],
                'lineTotalText' => self::formatVnd($line['lineTotalVnd']),
            ], $concessions),
            'totalText' => self::formatVnd((int) $booking['total_vnd']),
            'tickets' => $status === 'confirmed' ? $this->tickets($id, $seats) : [],
        ];
    }

    public static function formatLocalTime(string $timestamp, string $displayTimezone): string
    {
        return (new DateTimeImmutable($timestamp, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($displayTimezone))->format('d/m/Y H:i');
    }

    public static function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.') . ' đ';
    }

    private function tickets(int $bookingId, array $seats): array
    {
        $tickets = (new TicketQueries($this->connection))->ticketsForDisplay($bookingId);
        if ($tickets !== [] && $this->vault === null) {
            throw new TokenVaultException('Thiếu bộ giải mã vé.');
        }
        if (count($tickets) !== count($seats)) {
            throw new UnexpectedValueException('Số vé không khớp số ghế.');
        }

        // Hai lần đọc booking_items dùng cùng thứ tự, và ghế của đơn là snapshot bất biến.
        $seatIds = array_column((new PaymentRecordQueries($this->connection))->bookingItemSeats($bookingId), 'seatId');
        if ($seatIds !== array_column($tickets, 'seatId')) {
            throw new UnexpectedValueException('Vé không khớp ghế của đơn.');
        }

        $view = [];
        foreach ($tickets as $index => $ticket) {
            $state = $ticket['state'];
            $qrDataUri = null;
            if ($state === 'issued' || $state === 'checked_in') {
                try {
                    $qrDataUri = $this->renderer->dataUri($this->vault->decrypt($ticket['ciphertext'], $ticket['keyId']));
                } catch (TokenVaultException $failure) {
                    error_log('[account.bookings] ticket qr unavailable: ' . $failure::class);
                }
            }
            $view[] = [
                'seatCode' => $seats[$index]['seatCode'],
                'state' => $state,
                'stateLabel' => self::TICKET_STATE_LABELS[$state],
                'qrDataUri' => $qrDataUri,
            ];
        }

        return $view;
    }
}
