<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Ticket\BookingTicketReadService;
use App\Services\Ticket\TicketQrRenderer;
use App\Services\Ticket\TicketQueries;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/** @group integration */
final class BookingTicketReadServiceTest extends TestCase
{
    use OutboxFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture('BookingTicketReadServiceTest');
    }

    public function testConfirmedUserBookingHasOneQrPerSeat(): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2, withConcession: true);
        $booking = $fixture['booking'];
        $view = $this->reader($this->tokenVault)->forBooking($booking);
        $items = $this->itemsOf((int) $booking['id']);
        $renderer = new TicketQrRenderer();

        $this->assertSame('Đã xác nhận', $view['statusLabel']);
        $this->assertCount(2, $view['tickets']);
        foreach ($items as $index => $item) {
            $this->assertSame($item['seat_code_snapshot'], $view['tickets'][$index]['seatCode']);
            $this->assertSame(
                $renderer->dataUri($fixture['payload']['tickets'][$index]['rawToken']),
                $view['tickets'][$index]['qrDataUri']
            );
        }
        $this->assertSame(
            [['name' => 'Combo bắp & nước', 'quantity' => 2, 'lineTotalText' => '40.000 đ']],
            $view['concessions']
        );
        $this->assertSame('190.000 đ', $view['totalText']);
    }

    public function testCheckedInTicketStillRendersQrAndVoidDoesNot(): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2);
        [$checkedIn, $void] = $fixture['payload']['tickets'];
        $this->pdo->prepare("UPDATE tickets SET state = 'checked_in', checked_in_at = UTC_TIMESTAMP(6) WHERE id = ?")
            ->execute([$checkedIn['ticketId']]);
        $this->pdo->prepare("UPDATE tickets SET state = 'void' WHERE id = ?")->execute([$void['ticketId']]);

        $tickets = $this->reader($this->tokenVault)->forBooking($fixture['booking'])['tickets'];

        $this->assertSame(['Đã check-in', 'Đã hủy'], array_column($tickets, 'stateLabel'));
        $this->assertSame((new TicketQrRenderer())->dataUri($checkedIn['rawToken']), $tickets[0]['qrDataUri']);
        $this->assertNull($tickets[1]['qrDataUri']);
    }

    public function testNonConfirmedBookingRendersNoQr(): void
    {
        $booking = $this->pendingBooking($this->makeCustomer());
        $view = $this->reader(null)->forBooking($booking);

        $this->assertSame('pending_payment', $view['status']);
        $this->assertSame([], $view['tickets']);
    }

    public function testDecryptFailureHidesOnlyThatTicketAndLogsNoSecret(): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2);
        [$broken, $valid] = $fixture['payload']['tickets'];
        $otherVault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $ciphertext = $otherVault->encrypt($broken['rawToken'])['ciphertext'];
        $this->pdo->prepare('UPDATE tickets SET qr_token_ciphertext = ? WHERE id = ?')
            ->execute([$ciphertext, $broken['ticketId']]);
        $log = tempnam(sys_get_temp_dir(), 'booking-ticket-');
        $this->assertIsString($log);
        $previousLog = ini_set('error_log', $log);
        try {
            $this->assertIsString($previousLog);
            $tickets = $this->reader($this->tokenVault)->forBooking($fixture['booking'])['tickets'];
            $logText = file_get_contents($log);
        } finally {
            if (is_string($previousLog)) {
                ini_set('error_log', $previousLog);
            }
            unlink($log);
        }

        $this->assertNull($tickets[0]['qrDataUri']);
        $this->assertSame((new TicketQrRenderer())->dataUri($valid['rawToken']), $tickets[1]['qrDataUri']);
        $this->assertIsString($logText);
        $this->assertMatchesRegularExpression(
            '/\A(?:\[[^\]\r\n]+\] )?\[account\.bookings\] ticket qr unavailable: '
            . preg_quote(TokenVaultException::class, '/') . '\R\z/',
            $logText
        );
    }

    public function testMissingVaultForConfirmedBookingThrows(): void
    {
        $fixture = $this->confirmedBooking(guest: false);

        $this->expectException(TokenVaultException::class);
        $this->reader(null)->forBooking($fixture['booking']);
    }

    public function testFindPageByUserOrdersNewestFirstAndPaginates(): void
    {
        $owner = $this->makeCustomer();
        $older = $this->pendingBooking($owner);
        $newer = $this->pendingBooking($owner);
        $newest = $this->pendingBooking($owner);
        $other = $this->pendingBooking($this->makeCustomer());
        $guest = $this->pendingBooking(['sessionId' => $this->makeSession(), 'userId' => null]);
        $update = $this->pdo->prepare('UPDATE bookings SET created_at = ? WHERE id = ?');
        foreach ([
            [$older, '2000-01-01'], [$newer, '2000-01-02'], [$newest, '2000-01-02'],
            [$other, '2000-01-03'], [$guest, '2000-01-03'],
        ] as [$row, $date]) {
            $update->execute([$date . ' 00:00:00', $row['id']]);
        }
        $queries = $this->queries();

        $this->assertSame(
            [$newest['public_code'], $newer['public_code']],
            array_column($queries->pageByUser($owner['userId'], 2, 0), 'public_code')
        );
        $this->assertSame(
            [$older['public_code']],
            array_column($queries->pageByUser($owner['userId'], 2, 2), 'public_code')
        );
    }

    #[DataProvider('invalidPagination')]
    public function testFindPageByUserRejectsInvalidBounds(int $limit, int $offset): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queries()->pageByUser(1, $limit, $offset);
    }

    public static function invalidPagination(): array
    {
        return [[0, 0], [1, -1]];
    }

    public function testTicketsVisibleWhenMailJobHasFailed(): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2);
        // Email đã hết lượt gửi (nằm trong failed_jobs) cũng không ẩn vé của đơn.
        $jobId = $fixture['job']['row']['id'];
        $this->pdo->prepare(
            "INSERT INTO failed_jobs (uuid, connection, queue, payload, exception, failed_at)
             SELECT JSON_UNQUOTE(JSON_EXTRACT(payload, '$.uuid')), 'database', queue, payload,
                    'booking mail mail_transport', UTC_TIMESTAMP() FROM jobs WHERE id = ?"
        )->execute([$jobId]);
        $this->pdo->prepare('DELETE FROM jobs WHERE id = ?')->execute([$jobId]);
        $this->assertCount(1, BookingMailJobs::of($this->pdo, (int) $fixture['booking']['id'], 'failed_jobs'));

        $tickets = $this->reader($this->tokenVault)->forBooking($fixture['booking'])['tickets'];

        $this->assertCount(2, $tickets);
        foreach ($tickets as $index => $ticket) {
            $this->assertSame(
                (new TicketQrRenderer())->dataUri($fixture['payload']['tickets'][$index]['rawToken']),
                $ticket['qrDataUri']
            );
        }
    }

    public static function ticketMismatches(): iterable
    {
        yield 'thiếu vé' => ['missing', 'Số vé không khớp số ghế.'];
        yield 'vé của ghế khác' => ['other seat', 'Vé không khớp ghế của đơn.'];
    }

    /** Vé lệch ghế của đơn: dừng trước khi dựng QR, không gắn QR cho nhầm ghế. */
    #[DataProvider('ticketMismatches')]
    public function test_ticket_seat_mismatch_is_rejected(string $case, string $message): void
    {
        $fixture = $this->confirmedBooking(guest: false, seatCount: 2);
        $ticketId = $fixture['payload']['tickets'][1]['ticketId'];
        if ($case === 'missing') {
            $this->pdo->prepare('DELETE FROM tickets WHERE id = ?')->execute([$ticketId]);
        } else {
            $other = $this->pdo->prepare('SELECT seat_id FROM showtime_seats WHERE showtime_id = ?
                AND seat_id NOT IN (SELECT seat_id FROM tickets WHERE showtime_id = ?) LIMIT 1');
            $other->execute([$fixture['booking']['showtime_id'], $fixture['booking']['showtime_id']]);
            $seatId = $other->fetchColumn();
            $this->assertIsInt($seatId);
            // FK chặn dữ liệu lệch; tắt riêng cho phiên test này để dựng được hàng sai.
            $this->pdo->exec('SET SESSION foreign_key_checks = 0');
            try {
                $this->pdo->prepare('UPDATE tickets SET seat_id = ? WHERE id = ?')->execute([$seatId, $ticketId]);
            } finally {
                $this->pdo->exec('SET SESSION foreign_key_checks = 1');
            }
        }

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        $this->reader($this->tokenVault)->forBooking($fixture['booking']);
    }

    public function test_query_error_leaves_the_service_without_bindings(): void
    {
        $booking = $this->confirmedBooking(guest: false)['booking'];
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $pdo = new FaultInjectingPdo(
            'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['name'] . ';charset=utf8mb4',
            $config['user'],
            $config['password']
        );
        $this->assertSame(
            ['cinema_booking_test', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $pdo->query('SELECT DATABASE(), @@server_uuid')->fetch(PDO::FETCH_NUM)
        );
        $pdo->failExecute('/from `booking_items`/i', 1, 1205);

        try {
            $this->reader($this->tokenVault, $pdo)->forBooking($booking);
            $this->fail('Lỗi truy vấn phải nổi ra ngoài.');
        } catch (PDOException $failure) {
            $this->assertNotInstanceOf(QueryException::class, $failure);
            $this->assertSame($pdo->lastInjected(), $failure);
        }
    }

    private function queries(): TicketQueries
    {
        return new TicketQueries(LaravelConnection::on($this->pdo));
    }

    private function reader(?TokenVault $vault, ?PDO $pdo = null): BookingTicketReadService
    {
        return new BookingTicketReadService(
            LaravelConnection::on($pdo ?? $this->pdo),
            $vault,
            new TicketQrRenderer(),
            'Asia/Ho_Chi_Minh'
        );
    }

    private function pendingBooking(array $customer): array
    {
        $showtime = $this->makeFixture();
        $hold = $this->holdFor($customer['sessionId'], $showtime['showtimeId'], [$showtime['seats'][0]]);
        $view = (new BookingService(LaravelConnection::on($this->pdo)))->createFromHold(
            $customer['sessionId'],
            $customer['userId'],
            $hold,
            $customer['userId'] === null ? ['name' => 'Guest', 'email' => 'account-test@example.com'] : []
        );
        return $this->bookingByCode($view['code']);
    }
}
