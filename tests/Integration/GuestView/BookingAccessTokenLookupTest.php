<?php

declare(strict_types=1);

namespace App\Tests\Integration\GuestView;

use App\Services\Crypto\TokenVault;
use App\Services\Ticket\TicketQueries;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\LaravelConnection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class BookingAccessTokenLookupTest extends TestCase
{
    use OutboxFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture('BookingAccessTokenLookupTest');
    }

    public function testFindsActiveTokenOfConfirmedGuestBooking(): void
    {
        $fixture = $this->confirmedBooking(guest: true);
        $hash = TokenVault::hashToken($fixture['payload']['accessToken']);

        $this->assertSame((int) $fixture['booking']['id'], $this->lookup()->activeBookingIdByTokenHash($hash));
    }

    public function testExpiredRevokedAndUnknownReturnNull(): void
    {
        $fixture = $this->confirmedBooking(guest: true);
        $hash = TokenVault::hashToken($fixture['payload']['accessToken']);
        $lookup = $this->lookup();

        $this->pdo->prepare('UPDATE booking_access_tokens
            SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE token_hash = ?')->execute([$hash]);
        $this->assertNull($lookup->activeBookingIdByTokenHash($hash));

        $this->pdo->prepare('UPDATE booking_access_tokens
            SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY, revoked_at = UTC_TIMESTAMP(6)
            WHERE token_hash = ?')->execute([$hash]);
        $this->assertNull($lookup->activeBookingIdByTokenHash($hash));
        $this->assertNull($lookup->activeBookingIdByTokenHash(random_bytes(32)));
    }

    public function testBoundaryUsesDatabaseClock(): void
    {
        $fixture = $this->confirmedBooking(guest: true);
        $hash = TokenVault::hashToken($fixture['payload']['accessToken']);
        $timezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Pacific/Kiritimati');
            $this->pdo->prepare('UPDATE booking_access_tokens
                SET expires_at = UTC_TIMESTAMP(6) + INTERVAL 5 SECOND WHERE token_hash = ?')->execute([$hash]);
            $this->assertSame((int) $fixture['booking']['id'], $this->lookup()->activeBookingIdByTokenHash($hash));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    #[DataProvider('wrongHashLengths')]
    public function testRejectsWrongHashLength(string $hash): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->lookup()->activeBookingIdByTokenHash($hash);
    }

    public static function wrongHashLengths(): iterable
    {
        yield '31 byte' => [str_repeat('a', 31)];
        yield '33 byte' => [str_repeat('a', 33)];
        yield 'hex 64 ký tự' => [str_repeat('a', 64)];
    }

    private function lookup(): TicketQueries
    {
        return new TicketQueries(LaravelConnection::on($this->pdo));
    }
}
