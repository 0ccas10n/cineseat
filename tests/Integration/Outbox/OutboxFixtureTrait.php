<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Contracts\Payment\VerifiedNotification;
use App\Core\Database;
use App\Legacy\Models\OutboxMessage;
use App\Services\BookingService;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Services\Crypto\TokenVault;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use PDO;

trait OutboxFixtureTrait
{
    use BookingFixtureTrait;

    private TokenVault $tokenVault;
    private string $tokenKeySpec;
    private string $outboxPrefix;
    /** @var list<int> */
    private array $outboxIds = [];

    private function setUpOutboxFixture(): void
    {
        $this->setUpHoldFixture();
        $this->tokenKeySpec = 'k1:' . base64_encode(random_bytes(32));
        $this->tokenVault = TokenVault::fromKeySpec($this->tokenKeySpec);
        $this->outboxPrefix = 'm5a1-test:' . bin2hex(random_bytes(16)) . ':';
        $this->lockAndSnapshot();
        $this->assertNoForeignDueOutbox();
    }

    private function tearDownOutboxFixture(string $label): void
    {
        try {
            if ($this->lockHeld) {
                if ($this->pdo->inTransaction()) {
                    $this->assertTrue($this->pdo->rollBack());
                }
                $this->pdo->prepare('DELETE FROM outbox_messages WHERE dedupe_key LIKE ?')
                    ->execute([$this->outboxPrefix . '%']);
            }
        } finally {
            $this->tearDownHoldFixture($label);
        }
    }

    private function secondPdo(): PDO
    {
        $pdo = Database::fromConfig(require dirname(__DIR__, 3) . '/config/cinema/database.php')->pdo();
        $identity = $pdo->query('SELECT DATABASE(), CURRENT_USER(), VERSION(), @@server_uuid')->fetch(PDO::FETCH_NUM);
        $this->assertSame(
            ['cinema_booking_test', 'cinema_app@%', '8.4.11', getenv('CINEMA_VERIFY_SERVER_UUID')],
            $identity
        );

        return $pdo;
    }

    private function insertTestMessage(
        string $eventType,
        int $aggregateId,
        string $payloadJson,
        int $availableOffsetSeconds
    ): int {
        $this->assertNoForeignDueOutbox();
        $encrypted = $this->tokenVault->encrypt($payloadJson);
        $this->pdo->prepare(
            "INSERT INTO outbox_messages
                (event_type, aggregate_type, aggregate_id, dedupe_key,
                 payload_ciphertext, key_id, available_at, created_at)
             VALUES (?, 'booking', ?, ?, ?, ?,
                     TIMESTAMPADD(SECOND, ?, '2000-01-01 00:00:00.000000'), UTC_TIMESTAMP(6))"
        )->execute([
            $eventType, $aggregateId, $this->outboxPrefix . bin2hex(random_bytes(8)),
            $encrypted['ciphertext'], $encrypted['keyId'], $availableOffsetSeconds,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->outboxIds[] = $id;

        return $id;
    }

    private function assertNoForeignDueOutbox(): void
    {
        $statement = $this->pdo->prepare(
            "SELECT id FROM outbox_messages
             WHERE status IN ('pending', 'processing')"
        );
        $statement->execute();
        $activeIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(
            [],
            array_values(array_diff($activeIds, $this->outboxIds)),
            'Có outbox pending hoặc processing ngoài fixture.'
        );
    }

    /** @return array{booking:array<string,mixed>,message:array<string,mixed>,payload:array<string,mixed>} */
    private function confirmedBooking(
        bool $guest = true,
        int $seatCount = 1,
        bool $withConcession = false,
        int $availableOffsetSeconds = 0
    ): array {
        $showtime = $this->makeFixture();
        $contact = [];
        if ($guest) {
            $customer = ['userId' => null, 'sessionId' => $this->makeSession()];
            $contact = ['name' => 'Khách vãng lai', 'email' => 'guest-' . bin2hex(random_bytes(6)) . '@example.com'];
        } else {
            $customer = $this->makeCustomer();
        }

        $hold = $this->holdFor(
            $customer['sessionId'],
            $showtime['showtimeId'],
            array_slice($showtime['seats'], 0, $seatCount)
        );
        $concessions = $withConcession
            ? [['concession_id' => $this->seedConcession(['name' => 'Combo bắp & nước']), 'quantity' => 2]]
            : [];
        $database = new Database(null, $this->pdo);
        $view = (new BookingService(LaravelConnection::on($database->pdo())))->createFromHold(
            $customer['sessionId'],
            $customer['userId'],
            $hold,
            $contact,
            $concessions
        );
        $payments = new PaymentService(
            LaravelConnection::on($database->pdo()),
            PaymentGatewayRegistry::fromConfig(
                ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'm5a1-test']],
                'test'
            ),
            $this->tokenVault
        );
        $started = $payments->startAttempt($view['code'], 'fake', $customer['userId'], $customer['sessionId']);
        $statement = $this->pdo->prepare(
            'SELECT merchant_ref, amount_vnd FROM payment_transactions WHERE public_code = ?'
        );
        $statement->execute([$started['paymentCode']]);
        $attempt = $statement->fetch();
        $this->assertIsArray($attempt);
        $notification = new VerifiedNotification(
            $attempt['merchant_ref'],
            null,
            (int) $attempt['amount_vnd'],
            VerifiedNotification::CAPTURED,
            random_bytes(32),
            null,
            ['outcome' => VerifiedNotification::CAPTURED]
        );
        $this->assertNoForeignDueOutbox();
        $applied = $payments->applyVerified('fake', $notification, 'm5a1-test-captured', 'ipn');
        $this->assertSame(ApplyOutcome::CONFIRMED, $applied->outcome);

        $booking = $this->bookingByCode($view['code']);
        $statement = $this->pdo->prepare(
            "SELECT id FROM outbox_messages WHERE aggregate_type = 'booking' AND dedupe_key = ?"
        );
        $statement->execute(['booking-confirmed:' . $booking['id'] . ':v1']);
        $id = (int) $statement->fetchColumn();
        $this->assertGreaterThan(0, $id);
        $this->outboxIds[] = $id;
        $this->pdo->prepare(
            "UPDATE outbox_messages SET available_at = TIMESTAMPADD(SECOND, ?, '2000-01-01 00:00:00.000000')
             WHERE id = ?"
        )->execute([$availableOffsetSeconds, $id]);

        $message = (new OutboxMessage($database))->findById($id);
        $this->assertIsArray($message);
        $payload = json_decode(
            $this->tokenVault->decrypt($message['payload_ciphertext'], $message['key_id']),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertIsArray($payload);

        return ['booking' => $booking, 'message' => $message, 'payload' => $payload];
    }
}
