<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use App\Database\OwnedTransaction;
use App\Services\Audit\AuditActor;
use App\Services\Audit\AuditLogger;
use App\Services\Crypto\TokenVault;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use LogicException;
use Throwable;

/** Quyết định check-in dưới khóa và ghi audit cùng transaction với vé. */
final class TicketCheckinService
{
    // shortcut: cửa sổ mở trước 60 phút, đưa vào config khi rạp cần đổi.
    private const WINDOW_BEFORE_MINUTES = 60;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $displayTimezone
    ) {
    }

    /** @return array{outcome:string,ticket?:array<string,string>} */
    public function checkIn(string $rawToken, int $staffUserId, AuditActor $actor): array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $rawToken) !== 1) {
            return ['outcome' => 'ticket_not_found'];
        }

        $hash = TokenVault::hashToken($rawToken);
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw new LogicException('Check-in không chạy trong transaction của caller.');
        }
        $pdo = OwnedTransaction::begin($this->connection);
        $tickets = new TicketQueries($this->connection);
        $open = true;

        try {
            $ticket = $tickets->lockForCheckinByHash($hash);
            // MySQL chốt UTC_TIMESTAMP lúc câu lệnh bắt đầu, kể cả khi câu lệnh phải chờ khóa.
            $now = $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            if (!is_string($now)) {
                throw new LogicException('Không đọc được thời gian DB để check-in.');
            }
            $result = $this->decision($ticket, $now);
            if ($result['outcome'] !== 'checked_in') {
                $open = false;
                OwnedTransaction::rollBack($this->connection, $pdo);
                return $result;
            }

            $id = (int) $ticket['id'];
            if ($tickets->markCheckedIn($id, $staffUserId, $now) !== 1) {
                throw new LogicException('Số dòng cập nhật vé không hợp lệ.');
            }
            (new AuditLogger(['ticket' => ['state', 'checked_in_at']]))->record(
                $pdo,
                $actor,
                'ticket.check_in',
                'ticket',
                $id,
                ['state' => 'issued'],
                ['state' => 'checked_in', 'checked_in_at' => $now]
            );
            // Commit lỗi: OwnedTransaction đã bỏ connection; có thể đã ghi, lượt quét sau sẽ cho biết.
            $open = false;
            OwnedTransaction::commit($this->connection, $pdo);

            return $result;
        } catch (Throwable $failure) {
            $error = OwnedTransaction::driverError($failure);
            if ($open) {
                try {
                    OwnedTransaction::rollBack($this->connection, $pdo);
                } catch (Throwable) {
                    throw new LogicException('Không thể rollback transaction check-in.', previous: $error);
                }
            }
            throw $error;
        }
    }

    /** @param array<string,mixed>|null $ticket */
    private function decision(?array $ticket, string $dbNow): array
    {
        if ($ticket === null) {
            return ['outcome' => 'ticket_not_found'];
        }
        if (
            $ticket['state'] === 'void'
            || $ticket['booking_status'] !== 'confirmed'
            || in_array($ticket['showtime_status'], ['cancelled', 'draft'], true)
        ) {
            return ['outcome' => 'ticket_void'];
        }

        $display = [
            'seatCode' => $ticket['seat_code_snapshot'],
            'movieTitle' => $ticket['movie_title_snapshot'],
            'roomCode' => $ticket['room_code'],
            'startsAtLocal' => $this->localTime($ticket['starts_at']),
            'bookingCodeShort' => substr($ticket['public_code'], 0, 8),
        ];
        if ($ticket['state'] === 'checked_in') {
            $display['checkedInAtLocal'] = $this->localTime($ticket['checked_in_at']);
            return ['outcome' => 'already_checked_in', 'ticket' => $display];
        }

        $utc = new DateTimeZone('UTC');
        $opens = (new DateTimeImmutable($ticket['starts_at'], $utc))->modify('-' . self::WINDOW_BEFORE_MINUTES . ' minutes');
        $now = new DateTimeImmutable($dbNow, $utc);
        if ($now < $opens || $now > new DateTimeImmutable($ticket['ends_at'], $utc)) {
            $display['windowOpensAtLocal'] = $this->localTime($opens->format('Y-m-d H:i:s.u'));
            return ['outcome' => 'not_in_window', 'ticket' => $display];
        }

        $display['checkedInAtLocal'] = $this->localTime($dbNow);
        return ['outcome' => 'checked_in', 'ticket' => $display];
    }

    private function localTime(string $utc): string
    {
        return BookingTicketReadService::formatLocalTime($utc, $this->displayTimezone);
    }
}
