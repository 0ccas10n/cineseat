<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Contracts\Mail\MailMessage;
use App\Core\Database;
use App\Services\Outbox\BookingConfirmedEmail;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class BookingConfirmedEmailTest extends TestCase
{
    use OutboxFixtureTrait;

    private const APP_URL = 'https://cinema.example.com';
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private BookingConfirmedEmail $builder;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
        $this->builder = new BookingConfirmedEmail(
            new Database(null, $this->pdo),
            self::APP_URL . '/',
            'Cinema Booking',
            self::TIMEZONE
        );
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture(self::class);
    }

    public function testMailMessageRejectsHeaderInjection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MailMessage('guest@example.com', 'Khách', "a\r\nBcc: x@y", '<p>Thư</p>', 'Thư');
    }

    public function testGuestEmailLinkUsesFragmentNotQuery(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking();
        $email = $this->builder->build((int) $booking['id'], $payload);

        $link = self::APP_URL . '/bookings/view#token=' . $payload['accessToken'];
        $this->assertStringContainsString($link, $email->html);
        $this->assertStringContainsString($link, $email->text);
        $this->assertStringNotContainsString('?token=', $email->html);
        $this->assertStringNotContainsString('?token=', $email->text);
        $this->assertSame($booking['customer_email'], $email->toEmail);
    }

    public function testAuthenticatedEmailLinksToAccountBooking(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking(guest: false);
        $email = $this->builder->build((int) $booking['id'], $payload);

        $link = self::APP_URL . '/account/bookings/show?code=' . $booking['public_code'];
        $this->assertStringContainsString($link, $email->html);
        $this->assertStringContainsString($link, $email->text);
        $this->assertStringNotContainsString('#token=', $email->html);
        $this->assertStringNotContainsString('#token=', $email->text);
    }

    public function testEmailContainsNoTicketTokens(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking(seatCount: 2);
        $email = $this->builder->build((int) $booking['id'], $payload);
        $this->assertSame('Xác nhận đặt vé - Cinema Booking', $email->subject);
        $this->assertCount(2, $payload['tickets']);
        foreach ($payload['tickets'] as $ticket) {
            $this->assertFalse(str_contains($email->html, $ticket['rawToken']), 'HTML chứa raw ticket token.');
            $this->assertFalse(str_contains($email->text, $ticket['rawToken']), 'Text chứa raw ticket token.');
            $this->assertFalse(str_contains($email->subject, $ticket['rawToken']), 'Subject chứa raw ticket token.');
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
        $this->assertStringContainsString('&lt;b&gt;An &amp; Bình&lt;/b&gt;', $email->html);
        $this->assertStringContainsString('Phim &lt;i&gt;X&lt;/i&gt;', $email->html);
        $this->assertStringNotContainsString('<b>An', $email->html);
        $this->assertStringNotContainsString('Phim <i>X</i>', $email->html);
        $this->assertStringContainsString('<b>An & Bình</b>', $email->text);
        $this->assertStringContainsString('Phim <i>X</i>', $email->text);
    }

    public function testBodyListsSeatsConcessionsTotalAndLocalTime(): void
    {
        ['booking' => $booking, 'payload' => $payload] = $this->confirmedBooking(seatCount: 2, withConcession: true);
        $id = (int) $booking['id'];
        $email = $this->builder->build($id, $payload);

        foreach ($this->itemsOf($id) as $seat) {
            $line = $seat['seat_code_snapshot'] . ' (' . $seat['seat_type_snapshot'] . ')';
            $this->assertStringContainsString($line, $email->html);
            $this->assertStringContainsString($line, $email->text);
        }
        $concessions = $this->bookingConcessionsOf($id);
        $this->assertCount(1, $concessions);
        $this->assertSame(2, (int) $concessions[0]['quantity']);
        $this->assertStringContainsString('Combo bắp &amp; nước × 2 = 40.000 đ', $email->html);
        $this->assertStringContainsString('Combo bắp & nước × 2 = 40.000 đ', $email->text);
        $total = number_format((int) $booking['total_vnd'], 0, ',', '.') . ' đ';
        $local = $this->utc($this->showtimeColumn((int) $booking['showtime_id'], 'starts_at'))
            ->setTimezone(new DateTimeZone(self::TIMEZONE))->format('d/m/Y H:i');

        foreach ([$email->html, $email->text] as $body) {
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
