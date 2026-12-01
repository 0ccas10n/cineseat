<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;
use App\Services\Crypto\TokenVault;

/**
 * Phát vé lúc confirm (M2b) — 1 vé/`booking_item`, raw token chỉ trả cho caller
 * (`PaymentService::applyVerified`) để đưa vào payload job email đã mã hóa; DB chỉ giữ hash/ciphertext.
 *
 * Dùng CHUNG connection và transaction đang mở của `PaymentService` (D4, plan M2b).
 */
final class TicketIssuer
{
    private readonly PaymentRecordQueries $records;

    public function __construct(
        Connection $connection,
        private readonly TokenVault $tokenVault
    ) {
        $this->records = new PaymentRecordQueries($connection);
    }

    /** @return list<array{ticketId:int,rawToken:string}> */
    public function issueForBooking(int $bookingId, int $showtimeId, string $now): array
    {
        $items = $this->records->bookingItemSeats($bookingId);
        if ($items === []) {
            throw PaymentException::of(
                PaymentException::INCONSISTENT_STATE,
                "Booking {$bookingId} không có booking_items để phát vé."
            );
        }

        $rows = [];
        $rawTokens = [];
        foreach ($items as $item) {
            $token = $this->tokenVault->newToken();
            ['ciphertext' => $ciphertext, 'keyId' => $keyId] = $this->tokenVault->encrypt($token['raw']);
            $rows[] = [
                'publicCode' => bin2hex(random_bytes(24)),
                'bookingItemId' => $item['id'],
                'bookingId' => $bookingId,
                'showtimeId' => $showtimeId,
                'seatId' => $item['seatId'],
                'qrTokenHash' => $token['hash'],
                'qrTokenCiphertext' => $ciphertext,
                'qrKeyId' => $keyId,
                'issuedAt' => $now,
            ];
            $rawTokens[] = $token['raw'];
        }

        $inserted = $this->records->insertTickets($rows);
        if ($inserted !== count($rows)) {
            throw PaymentException::of(
                PaymentException::INCONSISTENT_STATE,
                "Phát vé cho booking {$bookingId} không đủ: ghi {$inserted}/" . count($rows) . '.'
            );
        }

        // ticketId thật = lastInsertId() của INSERT nhiều VALUES là id dòng ĐẦU (AUTO_INCREMENT
        // tăng dần liên tục trong 1 câu) — đọc lại để trả đúng id từng vé, không giả định cộng dồn.
        $issued = [];
        foreach ($this->records->issuedTickets($bookingId) as $index => $ticketRow) {
            $issued[] = ['ticketId' => $ticketRow['id'], 'rawToken' => $rawTokens[$index]];
        }

        return $issued;
    }
}
