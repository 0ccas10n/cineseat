<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Contracts\Payment\VerifiedNotification;
use App\Services\Audit\AuditActor;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\ApplyOutcome;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;

/** Lượt thanh toán qua cổng giả lập ở các trạng thái mà sổ hoàn tiền và đối soát tay cần (M7). */
trait RefundFixtureTrait
{
    use BookingFixtureTrait;

    private AuditActor $actor;
    /** @var list<int> lượt do test tạo: audit không nằm trong dọn dẹp chung */
    private array $attemptIds = [];

    private function setUpRefundFixture(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
        $this->actor = new AuditActor('staff', $this->makeCustomer()['userId'], null, null);
    }

    private function tearDownRefundFixture(string $label): void
    {
        if (!$this->pdo->inTransaction()) {
            foreach ($this->attemptIds as $id) {
                foreach (['refunds' => 'refund', 'payment_reviews' => 'payment_review'] as $table => $entity) {
                    $this->pdo->prepare("DELETE FROM audit_logs WHERE entity_type = '{$entity}'
                        AND entity_id IN (SELECT id FROM {$table} WHERE transaction_id = ?)")->execute([$id]);
                }
                $this->pdo->prepare("DELETE FROM audit_logs WHERE entity_type = 'payment_transaction' AND entity_id = ?")
                    ->execute([$id]);
            }
        }
        $this->tearDownHoldFixture($label);
    }

    /** @return array<string,mixed> lượt đang chờ cổng của một đơn pending_payment 75.000đ */
    private function attempt(): array
    {
        $fixture = $this->makeFixture();
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fixture['showtimeId'], [$fixture['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->pdo)))->createFromHold($customer['sessionId'], $customer['userId'], $hold);
        $fx = ['bookingCode' => $booking['code'], 'showtimeId' => $fixture['showtimeId'], 'customer' => $customer];
        $view = $this->pay($fx);
        $row = $this->one('SELECT id, booking_id, merchant_ref FROM payment_transactions WHERE public_code = ?', $view['paymentCode']);
        $this->attemptIds[] = (int) $row['id'];

        return ['id' => (int) $row['id'], 'booking_id' => (int) $row['booking_id'], 'ref' => $row['merchant_ref']] + $fx;
    }

    /** @return array<string,mixed> tiền tới sau khi đơn hủy: review `late_capture` và một refund `requested` */
    private function lateCapture(): array
    {
        $fx = $this->attempt();
        $this->cancel($fx);
        $this->notify($fx, 'late', 75000, VerifiedNotification::CAPTURED);

        return $fx + [
            'review' => (int) $this->one('SELECT id FROM payment_reviews WHERE transaction_id = ?', $fx['id'])['id'],
            'refund' => (int) $this->one('SELECT id FROM refunds WHERE transaction_id = ?', $fx['id'])['id'],
        ];
    }

    /** @return array<string,mixed> lượt thắng của đơn đã phát vé */
    private function confirmed(): array
    {
        $fx = $this->attempt();
        $this->notify($fx, 'paid', 75000, VerifiedNotification::CAPTURED);

        return $fx;
    }

    private function cancel(array $fx): void
    {
        (new BookingService(LaravelConnection::on($this->pdo)))
            ->cancelPending($fx['customer']['userId'], $fx['customer']['sessionId'], $fx['bookingCode']);
    }

    private function notify(array $fx, string $key, int $amount, string $outcome): ApplyOutcome
    {
        $notification = new VerifiedNotification($fx['ref'], null, $amount, $outcome, hash('sha256', $fx['ref'] . $key, true), null, []);

        return $this->paymentService()->applyVerified('fake', $notification, $key, 'ipn');
    }

    private function pay(array $fx): array
    {
        return $this->paymentService()->startAttempt($fx['bookingCode'], 'fake', $fx['customer']['userId'], $fx['customer']['sessionId']);
    }

    private function fakeRegistry(): PaymentGatewayRegistry
    {
        return PaymentGatewayRegistry::fromConfig(
            ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'refund-secret']],
            'test'
        );
    }

    private function paymentService(): PaymentService
    {
        return new PaymentService(
            LaravelConnection::on($this->pdo),
            $this->fakeRegistry(),
            TokenVault::fromKeySpec('k1:' . base64_encode(str_repeat('a', 32)))
        );
    }

    /** Dòng `requested` thứ hai như pipeline tạo cho lý do review khác trên cùng khoản thu. */
    private function forceRequested(int $transactionId, int $amount, ?int $reviewId = null): int
    {
        $this->pdo->prepare("INSERT INTO refunds (public_code, transaction_id, review_id, amount_vnd, currency, refund_ref,
                provider, merchant_account_code, reason, status, created_at, updated_at)
            SELECT ?, id, ?, ?, 'VND', ?, provider, merchant_account_code, 'fixture', 'requested', UTC_TIMESTAMP(6),
                UTC_TIMESTAMP(6) FROM payment_transactions WHERE id = ?")
            ->execute([bin2hex(random_bytes(24)), $reviewId, $amount, bin2hex(random_bytes(24)), $transactionId]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function row(int $attemptId): array
    {
        return $this->one('SELECT * FROM payment_transactions WHERE id = ?', $attemptId);
    }

    /** @return array<string,mixed> */
    private function refund(int $id): array
    {
        return $this->one('SELECT * FROM refunds WHERE id = ?', $id);
    }

    /** @return array<string,mixed> */
    private function review(int $id): array
    {
        return $this->one('SELECT * FROM payment_reviews WHERE id = ?', $id);
    }

    /** @return list<array<string,mixed>> */
    private function refundsOf(int $transactionId): array
    {
        return $this->all('SELECT * FROM refunds WHERE transaction_id = ? ORDER BY id', $transactionId);
    }

    /** @return list<string> */
    private function auditActions(string $entity, int $id): array
    {
        return array_column($this->all(
            "SELECT action FROM audit_logs WHERE entity_type = '{$entity}' AND entity_id = ? ORDER BY id",
            $id
        ), 'action');
    }

    /** @return array<string,mixed> */
    private function one(string $sql, int|string $key): array
    {
        $rows = $this->all($sql, $key);
        $this->assertNotEmpty($rows, $sql);

        return $rows[0];
    }

    /** @return list<array<string,mixed>> */
    private function all(string $sql, int|string $key): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$key]);

        return $statement->fetchAll();
    }
}
