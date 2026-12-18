<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Services\Crypto\TokenVault;
use App\Tests\Integration\Outbox\OutboxFixtureTrait;
use App\Tests\Support\BookingMailJobs;
use PHPUnit\Framework\TestCase;

/**
 * Admin gửi lại mail xác nhận của đơn đã thanh toán: đơn khách vãng lai nhận token xem đơn mới, đơn có tài khoản
 * không phát token; đơn chưa thanh toán, mã lạ và người không đủ quyền bị từ chối, không xếp job nào.
 *
 * @group integration
 */
final class AdminBookingMailResendTest extends TestCase
{
    use AdminApiFixtureTrait;
    use OutboxFixtureTrait;

    private const RESEND = '/api/admin/bookings/resend-mail';

    protected function setUp(): void
    {
        $this->setUpOutboxFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownOutboxFixture('AdminBookingMailResendTest');
    }

    public function testGuestBookingGetsFreshTokenAndOneMoreJob(): void
    {
        $fx = $this->confirmedBooking();
        $id = (int) $fx['booking']['id'];

        $this->assertSame('queued', $this->ok($this->post(self::RESEND, ['code' => $fx['booking']['public_code']]))['outcome']);

        $jobs = BookingMailJobs::of($this->pdo, $id);
        $this->assertCount(2, $jobs, 'Job gốc còn nguyên, thêm đúng một job mới.');
        $fresh = BookingMailJobs::data($this->dispatchVault(), $jobs[1]['job']);
        $this->assertSame($fx['booking']['public_code'], $fresh['bookingCode']);
        $this->assertIsString($fresh['accessToken']);
        $this->assertNotSame($fx['payload']['accessToken'], $fresh['accessToken'], 'Token mới, không dùng lại token cũ.');
        $this->assertSame(2, $this->tokenRows($id));
        $this->assertSame(1, $this->tokenRowsWithHash($id, TokenVault::hashToken($fresh['accessToken'])));
    }

    public function testAccountBookingGetsNoToken(): void
    {
        $fx = $this->confirmedBooking(guest: false);
        $id = (int) $fx['booking']['id'];

        $this->ok($this->post(self::RESEND, ['code' => $fx['booking']['public_code']]));

        $jobs = BookingMailJobs::of($this->pdo, $id);
        $this->assertCount(2, $jobs);
        $this->assertNull(BookingMailJobs::data($this->dispatchVault(), $jobs[1]['job'])['accessToken']);
        $this->assertSame(0, $this->tokenRows($id));
    }

    public function testUnconfirmedBookingRejectedWithoutQueueingAnything(): void
    {
        $fx = $this->confirmedBooking();
        $id = (int) $fx['booking']['id'];
        $this->pdo->prepare("UPDATE bookings SET status = 'cancelled', confirmed_payment_id = NULL, confirmed_at = NULL WHERE id = ?")->execute([$id]);

        $this->assertError(409, 'booking_not_confirmed', $this->post(self::RESEND, ['code' => $fx['booking']['public_code']]));

        $this->assertCount(1, BookingMailJobs::of($this->pdo, $id));
        $this->assertSame(1, $this->tokenRows($id));
    }

    public function testUnknownAndMalformedCodes(): void
    {
        $this->assertError(404, 'booking_not_found', $this->post(self::RESEND, ['code' => 'khong-co']));
        foreach (['', 'a b', str_repeat('a', 49), "x'--"] as $code) {
            $this->assertError(400, 'invalid_request', $this->post(self::RESEND, ['code' => $code]));
        }
        $this->assertError(400, 'invalid_request', $this->post(self::RESEND, []));
    }

    public function testOnlyAdminWithCsrfCanResend(): void
    {
        $fx = $this->confirmedBooking();
        $id = (int) $fx['booking']['id'];
        $form = ['code' => $fx['booking']['public_code']];

        $this->assertSame(403, $this->post(self::RESEND, $form, $this->account('staff'))->getStatus());
        $this->assertSame(403, $this->post(self::RESEND, $form, null, null)->getStatus());

        $this->assertCount(1, BookingMailJobs::of($this->pdo, $id));
    }

    /** Khóa mà route thật dùng (xem `dispatch` của `AdminApiFixtureTrait`), khác khóa của fixture. */
    private function dispatchVault(): TokenVault
    {
        return TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)));
    }

    private function tokenRows(int $bookingId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM booking_access_tokens WHERE booking_id = ?');
        $statement->execute([$bookingId]);

        return (int) $statement->fetchColumn();
    }

    private function tokenRowsWithHash(int $bookingId, string $hash): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM booking_access_tokens WHERE booking_id = ? AND token_hash = ?');
        $statement->execute([$bookingId, $hash]);

        return (int) $statement->fetchColumn();
    }
}
