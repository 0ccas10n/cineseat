<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Core\Database;
use App\Legacy\Models\Booking;
use App\Legacy\Models\PaymentTransaction;
use App\Services\BookingAccessPolicy;
use DateTimeImmutable;
use DateTimeZone;

/** Đọc trạng thái thanh toán theo quyền chủ đơn, không thay đổi dữ liệu. */
final class PaymentReadService
{
    public function __construct(private readonly Database $database, private readonly PaymentGatewayRegistry $registry)
    {
    }

    public function status(?int $userId, int $sessionId, string $bookingCode): array
    {
        if (preg_match('/\A[0-9a-f]{48}\z/D', $bookingCode) !== 1) {
            throw new \InvalidArgumentException('Mã booking không hợp lệ.');
        }
        $row = (new PaymentTransaction($this->database))->findBookingStatusSnapshot($bookingCode);
        if ($row === null || !BookingAccessPolicy::canAccess($row, $userId, $sessionId)) {
            throw PaymentException::of(PaymentException::BOOKING_NOT_FOUND, 'Không tìm thấy booking.');
        }
        $status = $row['booking_status'];
        if ($status === 'pending_payment' && $row['expires_at'] <= $row['server_now']) {
            $status = 'expired';
        }
        return [
            'ok' => true,
            'server_now' => $this->rfc3339($row['server_now']),
            'booking' => ['code' => $row['booking_code'], 'status' => $status, 'expires_at' => $this->rfc3339($row['expires_at'])],
            'payment' => $row['payment_code'] === null ? null : [
                'code' => $row['payment_code'], 'status' => $row['payment_status'], 'provider' => $row['provider'],
            ],
            'providers' => $this->availableProviders(),
            'requires_review' => $row['reconciliation_state'] === 'manual_review' || (bool) $row['open_review'],
        ];
    }

    public function availableProviders(): array
    {
        return $this->registry->availableProviders();
    }

    public function fakePayment(?int $userId, int $sessionId, string $merchantRef): array
    {
        if ($merchantRef === '' || strlen($merchantRef) > 128 || !$this->registry->isEnabled('fake')) {
            throw PaymentException::of(PaymentException::BOOKING_NOT_FOUND, 'Không tìm thấy booking.');
        }
        $gateway = $this->registry->forProvider('fake');
        $attempt = (new PaymentTransaction($this->database))->findByProviderMerchantRef('fake', $gateway->merchantAccountCode(), $merchantRef);
        $booking = $attempt === null ? null : (new Booking($this->database))->findById((int) $attempt['booking_id']);
        if ($booking === null || !BookingAccessPolicy::canAccess($booking, $userId, $sessionId)) {
            throw PaymentException::of(PaymentException::BOOKING_NOT_FOUND, 'Không tìm thấy booking.');
        }
        return ['bookingCode' => $booking['public_code'], 'merchantRef' => $merchantRef, 'amountVnd' => (int) $attempt['amount_vnd']];
    }

    private function rfc3339(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }
}
