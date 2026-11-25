<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use App\Core\Database;
use App\Legacy\Models\Ticket;
use App\Services\Audit\AuditActor;
use App\Services\Audit\AuditLogger;
use App\Services\Crypto\TokenVault;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Throwable;

/** Quyết định check-in dưới khóa và ghi audit cùng transaction với vé. */
final class TicketCheckinService
{
    // shortcut: cửa sổ mở trước 60 phút, đưa vào config khi rạp cần đổi.
    private const WINDOW_BEFORE_MINUTES = 60;

    public function __construct(
        private readonly Database $database,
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
        $pdo = $this->database->pdo();
        $tickets = new Ticket($this->database);
        if (!$pdo->beginTransaction()) {
            throw new LogicException('Không thể mở transaction check-in.');
        }

        try {
            $ticket = $tickets->lockForCheckinByHash($hash);
            // MySQL chốt UTC_TIMESTAMP lúc câu lệnh bắt đầu, kể cả khi câu lệnh phải chờ khóa.
            $now = $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            if (!is_string($now)) {
                throw new LogicException('Không đọc được thời gian DB để check-in.');
            }
            $result = $this->decision($ticket, $now);
            if ($result['outcome'] !== 'checked_in') {
                if (!$pdo->rollBack()) {
                    throw new LogicException('Không thể rollback transaction check-in.');
                }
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
            if (!$pdo->commit()) {
                throw new LogicException('Không thể commit transaction check-in.');
            }

            return $result;
        } catch (Throwable $failure) {
            if ($pdo->inTransaction() && !$pdo->rollBack()) {
                throw new LogicException('Không thể rollback transaction check-in.', previous: $failure);
            }
            throw $failure;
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
