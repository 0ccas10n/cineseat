<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\CancelsPaymentLink;
use App\Contracts\Payment\PaymentQuery;
use App\Contracts\Payment\QueryFailed;
use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use App\Services\BookingQueries;
use App\Services\SeatAllocationQueries;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/** Điều phối đối soát từ DB; gateway luôn nằm giữa hai transaction ngắn. */
final class PaymentReconciler
{
    // MySQL chờ khóa theo giây nguyên; giữ thêm 100ms cho phục hồi setting và đóng transaction.
    private const CLAIM_RESERVE_NS = 1_100_000_000;
    private const APPLY_RESERVE_NS = 100_000_000;

    public function __construct(
        private readonly Connection $connection,
        private readonly PaymentGatewayRegistry $registry,
        private readonly PaymentService $payments
    ) {
    }

    /** @return array{claimed:int,queried:int,resolved:int,deferred:int,failed:int,skipped:int} */
    public function run(int $limit = 20, int $budgetSeconds = 20): array
    {
        if ($limit < 1 || $limit > 20 || $budgetSeconds < 1 || $budgetSeconds > 20) {
            throw new InvalidArgumentException('Reconcile chỉ nhận limit/budget từ 1 đến 20.');
        }
        $deadline = hrtime(true) + $budgetSeconds * 1_000_000_000;
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'Reconcile phải sở hữu transaction.');
        }
        $run = ['claimed' => 0, 'queried' => 0, 'resolved' => 0, 'deferred' => 0, 'failed' => 0, 'skipped' => 0];
        $model = new PaymentQueries($this->connection);
        $records = new PaymentRecordQueries($this->connection);
        foreach (OwnedTransaction::read(fn (): array => $records->deferredAttemptIds($limit)) as $id) {
            if (hrtime(true) + self::CLAIM_RESERVE_NS > $deadline) {
                return $run;
            }
            if ($this->claim($id, bin2hex(random_bytes(16)), true, $deadline) !== null) {
                $run['deferred']++;
            }
        }
        $remaining = $limit - $run['deferred'];
        if ($remaining === 0 || hrtime(true) + self::CLAIM_RESERVE_NS > $deadline) {
            return $run;
        }
        $targets = $this->registry->queryTargets();
        [$due, $run['skipped']] = OwnedTransaction::read(function () use ($model, $remaining, $targets): array {
            $now = (new SeatAllocationQueries($this->connection))->dbNow();

            return [
                $model->dueReconcileIds($now, $remaining, 60, $targets),
                $model->countSkippedDue($now, 60, $targets),
            ];
        });
        foreach ($due as $id) {
            if (hrtime(true) + 5_000_000_000 + self::APPLY_RESERVE_NS > $deadline) {
                break;
            }
            $owner = bin2hex(random_bytes(16));
            $attempt = $this->claim($id, $owner, false, $deadline);
            if ($attempt === null) {
                continue;
            }
            $run['claimed']++;
            if (hrtime(true) + 5_000_000_000 + self::APPLY_RESERVE_NS > $deadline) {
                $this->applyBeforeDeadline(fn () => $this->payments->deferReconcile((string) $attempt['provider'], $id, $owner, false), $deadline);
                $run['deferred']++;
                break;
            }
            $gateway = $this->registry->forProvider((string) $attempt['provider']);
            if (
                $gateway->merchantAccountCode() !== $attempt['merchant_account_code']
                || $gateway->protocolVersion() !== $attempt['protocol_version']
            ) {
                throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Adapter query không khớp metadata đã lưu.');
            }
            $query = new PaymentQuery(
                (string) $attempt['merchant_ref'],
                (string) $attempt['provider'],
                (string) $attempt['merchant_account_code'],
                $attempt['gateway_transaction_id'],
                $attempt['request_id'],
                $attempt['protocol_version'],
                $attempt['provider_created_at'],
                $attempt['provider_created_at_raw'],
                $attempt['gateway_expires_at'],
                (int) $attempt['amount_vnd']
            );
            $run['queried']++;
            $started = hrtime(true);
            try {
                // shortcut: adapter chịu timeout I/O tối đa 5s; adapter thật M3/M4 phải đặt HTTP timeout trước khi bật scheduler.
                $result = $gateway->query($query);
                if (hrtime(true) - $started > 5_000_000_000) {
                    throw new QueryFailed('slow');
                }
            } catch (Throwable $e) {
                $run['failed']++;
                // Chỉ mã lý do: message của lỗi lạ có thể chứa dữ liệu của cổng.
                error_log(sprintf(
                    '[reconcile-payments] query_failed provider=%s attempt=%d reason=%s',
                    $attempt['provider'],
                    $id,
                    $e instanceof QueryFailed ? $e->reason : 'unexpected'
                ));
                $this->applyBeforeDeadline(fn () => $this->payments->deferReconcile((string) $attempt['provider'], $id, $owner), $deadline);
                continue;
            }
            if (!$this->applyBeforeDeadline(fn () => $this->payments->applyVerified((string) $attempt['provider'], $result, '', 'query', $id, $owner), $deadline)) {
                $run['deferred']++;
                continue;
            }
            $current = OwnedTransaction::read(fn (): ?array => $model->find($id));
            $run[$current['reconciliation_state'] === 'pending' ? 'deferred' : 'resolved']++;
            // Chỉ hủy khi lượt còn trong hàng đối soát: kết quả hủy phải được một lượt query sau xác nhận.
            if ($result->status === 'pending' && $current['reconciliation_state'] === 'pending'
                && $gateway instanceof CancelsPaymentLink) {
                $this->cancelLinkOfClosedBooking($gateway, $query, $attempt, $deadline);
            }
        }
        return $run;
    }

    /**
     * Cổng còn chờ trả mà đơn đã đóng thì xin cổng đóng link (M7 D10). Gọi ngoài transaction, không giữ lease và
     * không đổi gì trong DB: lượt query sau thấy link đóng mới chốt. Lỗi (gồm khách vừa trả) thì hỏi lại như thường.
     *
     * @param array<string,mixed> $attempt
     */
    private function cancelLinkOfClosedBooking(
        CancelsPaymentLink $gateway,
        PaymentQuery $query,
        array $attempt,
        int $deadline
    ): void {
        $booking = OwnedTransaction::read(
            fn (): ?array => (new BookingQueries($this->connection))->find((int) $attempt['booking_id'])
        );
        if ($booking === null || $booking['status'] === 'pending_payment') {
            return;
        }
        if (hrtime(true) + 5_000_000_000 > $deadline) {
            // Hết budget cho lượt này: lượt chạy kế hỏi và hủy ngay thay vì chờ hết giãn cách.
            if (hrtime(true) + self::APPLY_RESERVE_NS <= $deadline) {
                OwnedTransaction::read(function () use ($attempt): void {
                    $now = (new SeatAllocationQueries($this->connection))->dbNow();
                    (new PaymentQueries($this->connection))->expediteReconcile((int) $attempt['id'], $now);
                });
            }

            return;
        }
        try {
            $gateway->cancelPayment($query);
        } catch (Throwable $e) {
            error_log(sprintf(
                '[reconcile-payments] cancel_failed provider=%s attempt=%d reason=%s',
                $attempt['provider'],
                $attempt['id'],
                $e instanceof QueryFailed ? $e->reason : 'unexpected'
            ));
        }
    }

    /** Claim/quarantine recheck sau mutex, không lấy khóa attempt từ cold scan. */
    private function claim(int $id, string $owner, bool $quarantine, int $deadline): ?array
    {
        $model = new PaymentQueries($this->connection);
        $bookings = new BookingQueries($this->connection);
        $seats = new SeatAllocationQueries($this->connection);
        $preBooking = OwnedTransaction::read(function () use ($model, $bookings, $id): ?array {
            $pre = $model->find($id);

            return $pre === null ? null : $bookings->find((int) $pre['booking_id']);
        });
        if ($preBooking === null) {
            return null;
        }
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'Reconcile phải sở hữu transaction.');
        }
        for ($try = 0; $try < 2; $try++) {
            if (hrtime(true) + self::CLAIM_RESERVE_NS > $deadline) {
                return null;
            }
            $written = false;
            try {
                $pdo = OwnedTransaction::begin($this->connection);
            } catch (TransactionCleanupFailed $cleanup) {
                throw PaymentException::of(PaymentException::ROLLBACK_FAILED, 'Rollback reconcile không xác nhận.', [],
                    $cleanup->getPrevious() ?? $cleanup, $cleanup->original);
            }
            try {
                // Giới hạn chờ mutex theo budget; phục hồi session setting trước nghiệp vụ/commit.
                $previousWait = (int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
                $waitSeconds = min($previousWait, 5, (int) (($deadline - hrtime(true) - self::APPLY_RESERVE_NS) / 1_000_000_000));
                if ($waitSeconds < 1) {
                    $this->rollbackClaim($pdo);
                    return null;
                }
                $pdo->exec('SET SESSION innodb_lock_wait_timeout=' . $waitSeconds);
                try {
                    $showtime = $seats->lockShowtime((int) $preBooking['showtime_id']);
                    // Mutex đã có: không dành thêm một timeout đầy đủ cho từng khóa con.
                    $pdo->exec('SET SESSION innodb_lock_wait_timeout=0');
                    $now = $seats->dbNow();
                    $booking = $bookings->lockById((int) $preBooking['id']);
                    $attempt = null;
                    foreach ($model->lockByBooking((int) $preBooking['id']) as $locked) {
                        if ((int) $locked['id'] === $id) {
                            $attempt = $locked;
                        }
                    }
                } finally {
                    $pdo->exec('SET SESSION innodb_lock_wait_timeout=' . $previousWait);
                }
                if (hrtime(true) + self::APPLY_RESERVE_NS > $deadline) {
                    $this->rollbackClaim($pdo);
                    return null;
                }
                if ($attempt === null || $booking === null || $showtime === null
                    || $booking['showtime_id'] !== $preBooking['showtime_id']) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Reconcile mất binding dưới khóa.');
                }
                $deferred = (new PaymentRecordQueries($this->connection))->hasDeferredReview($id);
                $claimed = null;
                if (hrtime(true) + self::APPLY_RESERVE_NS > $deadline) {
                    $this->rollbackClaim($pdo);
                    return null;
                }
                if ($deferred && $attempt['reconciliation_state'] !== 'manual_review') {
                    $written = true;
                    if ($model->setReconciliation($id, 'manual_review', null, $now) !== 1) {
                        throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không quarantine được audit legacy.');
                    }
                    $claimed = $quarantine ? $attempt : null;
                } elseif (!$deferred && !$quarantine && $attempt['reconciliation_state'] === 'pending'
                    && ($attempt['next_reconcile_at'] === null || $attempt['next_reconcile_at'] <= $now)
                    && ($attempt['reconcile_locked_until'] === null || $attempt['reconcile_locked_until'] <= $now)
                    && ($attempt['status'] !== 'creating' || $this->utc($attempt['created_at'])->modify('+60 seconds') <= $this->utc($now))) {
                    $written = true;
                    if (($booking['status'] !== 'pending_payment' || $booking['expires_at'] <= $now || $showtime['sales_close_at'] <= $now)
                        && in_array($attempt['status'], ['creating', 'pending', 'unknown'], true)) {
                        if ($bookings->closeAttempts([$id], $now) !== 1) {
                            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không đóng được attempt trước claim.');
                        }
                    }
                    $until = $this->utc($now)->modify('+60 seconds')->format('Y-m-d H:i:s.u');
                    if ($model->claimReconcile($id, $owner, $now, $until) !== 1) {
                        throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không claim được dưới khóa.');
                    }
                    $claimed = $model->find($id);
                }
            } catch (Throwable $e) {
                $e = OwnedTransaction::driverError($e);
                if ($e instanceof PaymentException && $e->reason() === PaymentException::ROLLBACK_FAILED) {
                    throw $e;
                }
                $this->rollbackClaim($pdo, $e);
                if ($e instanceof PDOException && $try === 0 && in_array((int) ($e->errorInfo[1] ?? 0), [1213, 1205], true)) {
                    if (hrtime(true) + 5_000_000_000 > $deadline) {
                        return null;
                    }
                    continue;
                }
                throw $e;
            }
            if (hrtime(true) >= $deadline) {
                $this->rollbackClaim($pdo);
                return null;
            }
            try {
                OwnedTransaction::commit($this->connection, $pdo);
            } catch (Throwable $e) {
                throw PaymentException::of($written ? PaymentException::COMMIT_OUTCOME_UNKNOWN : PaymentException::TRANSACTION_CLOSE_FAILED,
                    'Commit reconcile không xác nhận.', [], $e);
            }
            return $claimed;
        }
        return null;
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /** Hết budget/tranh mutex: giữ lease tự hết hạn, không mở tx khác chỉ để clear lease. */
    private function applyBeforeDeadline(callable $apply, int $deadline): bool
    {
        if (hrtime(true) + self::APPLY_RESERVE_NS > $deadline) {
            return false;
        }
        try {
            $apply();
            return true;
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1205 || $this->connection->transactionLevel() !== 0) {
                throw $e;
            }
            return false;
        }
    }

    private function rollbackClaim(PDO $pdo, ?Throwable $original = null): void
    {
        try {
            OwnedTransaction::rollBack($this->connection, $pdo);
        } catch (Throwable $rollback) {
            throw PaymentException::of(PaymentException::ROLLBACK_FAILED, 'Rollback reconcile không xác nhận.', [], $rollback, $original);
        }
        // Như PaymentService: kết nối vừa bị DB rollback vì deadlock không được dùng lại.
        if ($original instanceof PDOException && (int) ($original->errorInfo[1] ?? 0) === 1213) {
            $this->connection->disconnect();
        }
    }
}
