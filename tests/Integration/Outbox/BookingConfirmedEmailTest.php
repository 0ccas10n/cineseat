<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Mail\BookingConfirmed;
use App\Services\Outbox\BookingConfirmedEmail;
use App\Tests\Support\LaravelConnection;
use App\Tests\TestCase;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/** @group integration */
final class BookingConfirmedEmailTest extends TestCase
{
    use OutboxFixtureTrait;

    private const APP_URL = 'https://cinema.example.com';
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private BookingConfirmedEmail $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOutboxFixture();
        $this->builder = new BookingConfirmedEmail(
            LaravelConnection::on($this->pdo),
            self::APP_URL . '/',
            'Cinema Booking',
            self::TIMEZONE
        );
    }

    protected function tearDown(): void
    {
        try {
            $this->tearDownOutboxFixture(self::class);
        } finally {
            parent::tearDown();
        }
    }

    public function testMailRejectsHeaderInjection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BookingConfirmed('guest@example.com', 'Khách', [], "a\r\nBcc: x@y");
    }

    /** Bản text giữ đúng từng dòng của template cũ. */
    public function testTextBodyKeepsTheOutboxLayout(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking(withConcession: true);
        $id = (int) $booking['id'];
        $this->pdo->prepare('UPDATE bookings SET customer_name = ? WHERE id = ?')->execute(['An <An> & "Bình"', $id]);
        $seat = $this->itemsOf($id)[0];
        $showtime = $this->pdo->prepare(
            'SELECT s.movie_title_snapshot, s.starts_at, c.name AS cinema_name, r.code AS room_code
             FROM showtimes s JOIN rooms r ON r.id = s.room_id JOIN cinemas c ON c.id = r.cinema_id WHERE s.id = ?'
        );
        $showtime->execute([$booking['showtime_id']]);
        $show = $showtime->fetch();
        $local = $this->utc($show['starts_at'])->setTimezone(new DateTimeZone(self::TIMEZONE))->format('d/m/Y H:i');
        $total = number_format((int) $booking['total_vnd'], 0, ',', '.') . ' đ';

        $text = $this->builder->build($id, $payload)->textBody();

        $this->assertSame(implode("\n", [
            'Xin chào An <An> & "Bình",',
            '',
            "Đơn đặt vé {$booking['public_code']} đã được xác nhận.",
            '',
            "Phim: {$show['movie_title_snapshot']}",
            "Rạp và phòng: {$show['cinema_name']} — {$show['room_code']}",
            "Giờ chiếu: {$local}",
            '',
            'Ghế',
            "- {$seat['seat_code_snapshot']} ({$seat['seat_type_snapshot']})",
            '',
            'Combo',
            '- Combo bắp & nước × 2 = 40.000 đ',
            '',
            "Tổng cộng: {$total}",
            'Xem đơn đặt vé: ' . self::APP_URL . '/bookings/view#token=' . $payload['accessToken'],
            '',
            'Cinema Booking',
        ]) . "\n", $text);
    }

    public function testGuestEmailLinkUsesFragmentNotQuery(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking();
        $email = $this->builder->build((int) $booking['id'], $payload);

        $link = self::APP_URL . '/bookings/view#token=' . $payload['accessToken'];
        $this->assertStringContainsString($link, $email->htmlBody());
        $this->assertStringContainsString($link, $email->textBody());
        $this->assertStringNotContainsString('?token=', $email->htmlBody());
        $this->assertStringNotContainsString('?token=', $email->textBody());
        $this->assertSame($booking['customer_email'], $email->toEmail);
    }

    public function testAuthenticatedEmailLinksToAccountBooking(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking(guest: false);
        $email = $this->builder->build((int) $booking['id'], $payload);

        $link = self::APP_URL . '/account/bookings/show?code=' . $booking['public_code'];
        $this->assertStringContainsString($link, $email->htmlBody());
        $this->assertStringContainsString($link, $email->textBody());
        $this->assertStringNotContainsString('#token=', $email->htmlBody());
        $this->assertStringNotContainsString('#token=', $email->textBody());
    }

    public function testEmailContainsNoTicketTokens(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking(seatCount: 2);
        $email = $this->builder->build((int) $booking['id'], $payload);
        $subject = $email->envelope()->subject;
        $this->assertSame('Xác nhận đặt vé - Cinema Booking', $subject);
        $this->assertCount(2, $payload['tickets']);
        foreach ($payload['tickets'] as $ticket) {
            $this->assertFalse(str_contains($email->htmlBody(), $ticket['rawToken']), 'HTML chứa raw ticket token.');
            $this->assertFalse(str_contains($email->textBody(), $ticket['rawToken']), 'Text chứa raw ticket token.');
            $this->assertFalse(str_contains($subject, $ticket['rawToken']), 'Subject chứa raw ticket token.');
        }
    }

    public function testHtmlEscapesCustomerAndMovieText(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking();
        $this->pdo->prepare('UPDATE bookings SET customer_name = ? WHERE id = ?')
            ->execute(['<b>An & Bình</b>', $booking['id']]);
        $this->pdo->prepare('UPDATE showtimes SET movie_title_snapshot = ? WHERE id = ?')
            ->execute(['Phim <i>X</i>', $booking['showtime_id']]);

        $email = $this->builder->build((int) $booking['id'], $payload);
        $this->assertStringContainsString('&lt;b&gt;An &amp; Bình&lt;/b&gt;', $email->htmlBody());
        $this->assertStringContainsString('Phim &lt;i&gt;X&lt;/i&gt;', $email->htmlBody());
        $this->assertStringNotContainsString('<b>An', $email->htmlBody());
        $this->assertStringNotContainsString('Phim <i>X</i>', $email->htmlBody());
        $this->assertStringContainsString('<b>An & Bình</b>', $email->textBody());
        $this->assertStringContainsString('Phim <i>X</i>', $email->textBody());
    }

    public function testBodyListsSeatsConcessionsTotalAndLocalTime(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking(seatCount: 2, withConcession: true);
        $id = (int) $booking['id'];
        $email = $this->builder->build($id, $payload);

        foreach ($this->itemsOf($id) as $seat) {
            $line = $seat['seat_code_snapshot'] . ' (' . $seat['seat_type_snapshot'] . ')';
            $this->assertStringContainsString($line, $email->htmlBody());
            $this->assertStringContainsString($line, $email->textBody());
        }
        $concessions = $this->bookingConcessionsOf($id);
        $this->assertCount(1, $concessions);
        $this->assertSame(2, (int) $concessions[0]['quantity']);
        $this->assertStringContainsString('Combo bắp &amp; nước × 2 = 40.000 đ', $email->htmlBody());
        $this->assertStringContainsString('Combo bắp & nước × 2 = 40.000 đ', $email->textBody());
        $total = number_format((int) $booking['total_vnd'], 0, ',', '.') . ' đ';
        $local = $this->utc($this->showtimeColumn((int) $booking['showtime_id'], 'starts_at'))
            ->setTimezone(new DateTimeZone(self::TIMEZONE))->format('d/m/Y H:i');

        foreach ([$email->htmlBody(), $email->textBody()] as $body) {
            $this->assertStringContainsString($booking['public_code'], $body);
            $this->assertStringContainsString($total, $body);
            $this->assertStringContainsString($local, $body);
        }
    }

    #[DataProvider('mismatchedBookings')]
    public function testRejectsMismatchedBooking(string $case, string $errorCode): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking();
        $id = (int) $booking['id'];
        switch ($case) {
            case 'bookingCode':
                $payload['bookingCode'] = 'wrong-code';
                break;
            case 'accessToken':
                $payload['accessToken'] = null;
                break;
            case 'tickets':
                unset($payload['tickets']);
                break;
            case 'missingBooking':
                $id = 0;
                break;
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($errorCode);
        $this->builder->build($id, $payload);
    }

    /** @return array<string,array{string,string}> */
    public static function mismatchedBookings(): array
    {
        return [
            'different code' => ['bookingCode', 'booking_mismatch'],
            'guest without access token' => ['accessToken', 'booking_mismatch'],
            'missing tickets' => ['tickets', 'payload_invalid'],
            'missing booking' => ['missingBooking', 'booking_mismatch'],
        ];
    }
}
