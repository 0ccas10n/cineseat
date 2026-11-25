<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Core\Database;
use App\Contracts\Payment\PaymentQuery;
use App\Legacy\Models\Booking;
use App\Legacy\Models\PaymentNotification;
use App\Legacy\Models\PaymentTransaction;
use App\Legacy\Models\Showtime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use Throwable;

/** Điều phối đối soát từ DB; gateway luôn nằm giữa hai transaction ngắn. */
final class PaymentReconciler
{
    // MySQL chờ khóa theo giây nguyên; giữ thêm 100ms cho phục hồi setting và đóng transaction.
    private const CLAIM_RESERVE_NS = 1_100_000_000;
    private const APPLY_RESERVE_NS = 100_000_000;

    public function __construct(
        private readonly Database $database,
        private readonly PaymentGatewayRegistry $registry,
        private readonly PaymentService $payments
    ) {
    }

    /** @return array{claimed:int,queried:int,resolved:int,deferred:int,failed:int} */
    public function run(int $limit = 20, int $budgetSeconds = 20): array
    {
        if ($limit < 1 || $limit > 20 || $budgetSeconds < 1 || $budgetSeconds > 20) {
            throw new InvalidArgumentException('Reconcile chỉ nhận limit/budget từ 1 đến 20.');
        }
        $deadline = hrtime(true) + $budgetSeconds * 1_000_000_000;
        if ($this->database->pdo()->inTransaction()) {
            throw PaymentException::of(PaymentException::CALLER_TRANSACTION, 'Reconcile phải sở hữu transaction.');
        }
        $run = ['claimed' => 0, 'queried' => 0, 'resolved' => 0, 'deferred' => 0, 'failed' => 0];
        $model = new PaymentTransaction($this->database);
        $notifications = new PaymentNotification($this->database);
        foreach ($notifications->findDeferredAttemptIds($limit) as $id) {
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
        $now = (string) $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        foreach ($model->findDueReconcileIds($now, $remaining, 60) as $id) {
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
                $attempt['gateway_expires_at']
            );
            $run['queried']++;
            $started = hrtime(true);
            try {
                // shortcut: adapter chịu timeout I/O tối đa 5s; adapter thật M3/M4 phải đặt HTTP timeout trước khi bật scheduler.
                $result = $gateway->query($query);
                if (hrtime(true) - $started > 5_000_000_000) {
                    throw new \RuntimeException('Query vượt budget adapter.');
                }
            } catch (Throwable) {
                $run['failed']++;
                $this->applyBeforeDeadline(fn () => $this->payments->deferReconcile((string) $attempt['provider'], $id, $owner), $deadline);
                continue;
            }
            if (!$this->applyBeforeDeadline(fn () => $this->payments->applyVerified((string) $attempt['provider'], $result, '', 'query', $id, $owner), $deadline)) {
                $run['deferred']++;
                continue;
            }
            $current = $model->findById($id);
            $run[$current['reconciliation_state'] === 'pending' ? 'deferred' : 'resolved']++;
        }
        return $run;
    }

    /** Claim/quarantine recheck sau mutex, không lấy khóa attempt từ cold scan. */
    private function claim(int $id, string $owner, bool $quarantine, int $deadline): ?array
    {
        $model = new PaymentTransaction($this->database);
        $bookings = new Booking($this->database);
        $pre = $model->findById($id);
        $preBooking = $pre === null ? null : $bookings->findById((int) $pre['booking_id']);
        if ($preBooking === null) {
            return null;
        }
        $pdo = $this->database->pdo();
        for ($try = 0; $try < 2; $try++) {
            if (hrtime(true) + self::CLAIM_RESERVE_NS > $deadline) {
                return null;
            }
            $written = false;
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            try {
                // Giới hạn chờ mutex theo budget; phục hồi session setting trước nghiệp vụ/commit.
                $previousWait = (int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
                $waitSeconds = min($previousWait, 5, (int) (($deadline - hrtime(true) - self::APPLY_RESERVE_NS) / 1_000_000_000));
                if ($waitSeconds < 1) {
                    $this->rollbackClaim();
                    return null;
                }
                $pdo->exec('SET SESSION innodb_lock_wait_timeout=' . $waitSeconds);
                try {
                    $showtime = (new Showtime($this->database))->lockById((int) $preBooking['showtime_id']);
                    // Mutex đã có: không dành thêm một timeout đầy đủ cho từng khóa con.
                    $pdo->exec('SET SESSION innodb_lock_wait_timeout=0');
                    $now = (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
                    $booking = $bookings->lockById((int) $preBooking['id']);
                    $attempt = null;
                    foreach ($model->lockByBookingId((int) $preBooking['id']) as $locked) {
                        if ((int) $locked['id'] === $id) {
                            $attempt = $locked;
                        }
                    }
                } finally {
                    $pdo->exec('SET SESSION innodb_lock_wait_timeout=' . $previousWait);
                }
                if (hrtime(true) + self::APPLY_RESERVE_NS > $deadline) {
                    $this->rollbackClaim();
                    return null;
                }
                if ($attempt === null || $booking === null || $showtime === null
                    || $booking['showtime_id'] !== $preBooking['showtime_id']) {
                    throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Reconcile mất binding dưới khóa.');
                }
                $deferred = (new PaymentNotification($this->database))->hasDeferredReview($id);
                $claimed = null;
                if (hrtime(true) + self::APPLY_RESERVE_NS > $deadline) {
                    $this->rollbackClaim();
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
                        if ($model->closeActive([$id], $now) !== 1) {
                            throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không đóng được attempt trước claim.');
                        }
                    }
                    $until = $this->utc($now)->modify('+60 seconds')->format('Y-m-d H:i:s.u');
                    if ($model->claimReconcile($id, $owner, $now, $until) !== 1) {
                        throw PaymentException::of(PaymentException::INCONSISTENT_STATE, 'Không claim được dưới khóa.');
                    }
                    $claimed = $model->findById($id);
                }
            } catch (Throwable $e) {
                if ($e instanceof PaymentException && $e->reason() === PaymentException::ROLLBACK_FAILED) {
                    throw $e;
                }
                $this->rollbackClaim($e);
                if ($e instanceof PDOException && $try === 0 && in_array((int) ($e->errorInfo[1] ?? 0), [1213, 1205], true)) {
                    if (hrtime(true) + 5_000_000_000 > $deadline) {
                        return null;
                    }
                    continue;
                }
                throw $e;
            }
            if (hrtime(true) >= $deadline) {
                $this->rollbackClaim();
                return null;
            }
            try {
                if ($pdo->commit() !== true) {
                    throw new \RuntimeException('Commit trả false.');
                }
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
            if ((int) ($e->errorInfo[1] ?? 0) !== 1205 || $this->database->pdo()->inTransaction()) {
                throw $e;
            }
            return false;
        }
    }

    private function rollbackClaim(?Throwable $original = null): void
    {
        $pdo = $this->database->pdo();
        try {
            if ($pdo->inTransaction() && $pdo->rollBack() !== true) {
                throw new \RuntimeException('Rollback trả false.');
            }
            if ($pdo->inTransaction()) {
                throw new \RuntimeException('Rollback chưa đóng transaction.');
            }
        } catch (Throwable $rollback) {
            throw PaymentException::of(PaymentException::ROLLBACK_FAILED, 'Rollback reconcile không xác nhận.', [], $rollback, $original);
        }
    }
}
