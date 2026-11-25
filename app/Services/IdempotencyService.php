<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Legacy\Models\IdempotencyKey;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Idempotency HTTP nguyên tử có lease + fencing token (F1a, TASKS 13.1;
 * docs/plans/2026-11-04-f1a-idempotency-lease.md).
 *
 * `claim()` chạy trong transaction ngắn riêng, commit TRƯỚC business transaction của
 * caller. Hàng mới mang `lease_token` 16 byte ngẫu nhiên và `lease_until` = DB now + 30 s;
 * chỉ người cầm token hiện tại mới hoàn tất được hàng đó.
 */
final class IdempotencyService
{
    public const LEASE_SECONDS = 30;
    public const TTL_SECONDS = 86400;
    public const KEY_PATTERN = '/\A[A-Za-z0-9_-]{8,128}\z/D';

    private readonly IdempotencyKey $keys;

    public function __construct(private readonly Database $database)
    {
        $this->keys = new IdempotencyKey($database);
    }

    /** Actor scope theo `user_sessions.id` (ổn định qua login, không dựa secret cookie). */
    public static function sessionScope(int $sessionId): string
    {
        return 'session:' . $sessionId;
    }

    /**
     * sha256 nhị phân của payload canonical (caller tự chuẩn hóa: sắp xếp, ép kiểu).
     *
     * @param array<string,mixed> $canonical
     */
    public static function hashPayload(array $canonical): string
    {
        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR), true);
    }

    /**
     * Giành key cho request. `$key` là giá trị header thô; `$requestHash` là sha256 nhị phân
     * của payload canonical.
     */
    public function claim(string $actorScope, string $route, string $key, string $requestHash): IdempotencyClaim
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('Idempotency-Key phải gồm 8–128 ký tự [A-Za-z0-9_-].');
        }
        if (strlen($requestHash) !== 32) {
            throw new InvalidArgumentException('requestHash phải là sha256 nhị phân 32 byte.');
        }

        return $this->shortTransaction('claim', function () use ($actorScope, $route, $key, $requestHash): IdempotencyClaim {
            $leaseToken = random_bytes(16);
            $id = $this->keys->upsertProcessing([
                'actorScopeHash' => hash('sha256', $actorScope, true),
                'route' => $route,
                'keyHash' => hash('sha256', $key, true),
                'requestHash' => $requestHash,
                'leaseToken' => $leaseToken,
                'leaseSeconds' => self::LEASE_SECONDS,
                'ttlSeconds' => self::TTL_SECONDS,
            ]);

            return $this->decide($id, $this->keys->lockById($id), $requestHash, $leaseToken);
        });
    }

    /**
     * Bảng quyết định của claim trên hàng đã khóa `FOR UPDATE` (plan F1a, xét theo thứ tự).
     * Mốc thời gian là `db_now` đọc cùng câu khóa; DATETIME(6) cùng định dạng nên so chuỗi đúng thứ tự.
     *
     * @param array<string,mixed>|null $row
     */
    private function decide(int $id, ?array $row, string $requestHash, string $leaseToken): IdempotencyClaim
    {
        if ($row === null) {
            throw $this->inconsistent("Không đọc lại được key idempotency {$id} sau IODKU.");
        }
        $now = (string) $row['db_now'];
        if ($row['lease_token'] === $leaseToken) {
            return IdempotencyClaim::claimed($id, $leaseToken);
        }
        if ((string) $row['expires_at'] <= $now) {
            // D3: key quá TTL coi như chưa từng dùng.
            $this->acquired($this->keys->resetExpired($id, $requestHash, $leaseToken, self::LEASE_SECONDS, self::TTL_SECONDS), $id);
            return IdempotencyClaim::claimed($id, $leaseToken);
        }
        if ($row['request_hash'] !== $requestHash) {
            return IdempotencyClaim::conflict();
        }
        if ($row['status'] === 'completed') {
            return IdempotencyClaim::replay((string) $row['resource_type'], (int) $row['resource_id'], (int) $row['http_status']);
        }
        if ($row['status'] === 'failed') {
            // D2: lỗi 4xx xác định đã rollback, không có resource ⇒ cho claim lại thay vì replay lỗi.
            $this->acquired($this->keys->reclaimFailed($id, $leaseToken, self::LEASE_SECONDS), $id);
            return IdempotencyClaim::claimed($id, $leaseToken);
        }
        if ($row['lease_until'] !== null && (string) $row['lease_until'] > $now) {
            return IdempotencyClaim::inProgress();
        }
        // Lease hết (hoặc NULL): tiếp quản bằng token mới; `<=>` khớp cả token cũ NULL.
        $this->acquired($this->keys->takeOver($id, $row['lease_token'], $leaseToken, self::LEASE_SECONDS), $id);
        return IdempotencyClaim::claimed($id, $leaseToken);
    }

    /** UPDATE giành lease trên hàng đã khóa phải đổi đúng 1 hàng; khác ⇒ trạng thái bất nhất. */
    private function acquired(int $affected, int $id): void
    {
        if ($affected !== 1) {
            throw $this->inconsistent("Không giành được lease key idempotency {$id} dù đã khóa hàng (affected {$affected}).");
        }
    }

    private function inconsistent(string $message): IdempotencyException
    {
        return IdempotencyException::of(IdempotencyException::INCONSISTENT_STATE, $message);
    }

    /**
     * Đánh dấu key hoàn tất — câu ghi CUỐI trong business transaction của caller, nên resource
     * và completion cùng một commit. Token lệch (bị tiếp quản) ⇒ StaleIdempotencyLease; caller
     * phải rollback toàn bộ.
     */
    public function complete(PDO $tx, int $id, string $leaseToken, string $resourceType, int $resourceId, int $httpStatus): void
    {
        // Khác connection hoặc ngoài tx thì completion không cùng commit với resource.
        if ($tx !== $this->database->pdo() || !$tx->inTransaction()) {
            throw new LogicException('complete() phải chạy trong business transaction đang mở trên cùng connection của service.');
        }
        if ($this->keys->markCompleted($id, $leaseToken, $resourceType, $resourceId, $httpStatus) !== 1) {
            throw new StaleIdempotencyLease("Lease idempotency {$id} không còn thuộc caller; không hoàn tất được.");
        }
    }

    /**
     * Nhả key sau lỗi 4xx XÁC ĐỊNH mà business tx đã rollback (không có resource), để client retry ngay
     * thay vì chờ lease. Transaction ngắn riêng; KHÔNG gọi khi commit không xác định.
     */
    public function fail(int $id, string $leaseToken, int $httpStatus): void
    {
        if ($httpStatus < 400 || $httpStatus > 499) {
            throw new InvalidArgumentException('fail() chỉ nhận HTTP status 400–499.');
        }
        $this->shortTransaction('fail', function () use ($id, $leaseToken, $httpStatus): void {
            if ($this->keys->markFailed($id, $leaseToken, $httpStatus) !== 1) {
                throw new StaleIdempotencyLease("Lease idempotency {$id} không còn thuộc caller; không đánh dấu failed.");
            }
        });
    }

    /**
     * Transaction ngắn của claim/fail, chạy đúng một lần, không retry. Caller đang mở tx ⇒ LogicException
     * trước khi chạm DB. Work ném lỗi ⇒ nếu connection còn transaction thì rollback đúng một lần
     * (rollback ném hoặc trả khác true ⇒ ROLLBACK_FAILED), ngược lại ném lại nguyên lỗi work.
     * Commit ném hoặc trả khác true ⇒ COMMIT_OUTCOME_UNKNOWN.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function shortTransaction(string $operation, callable $work): mixed
    {
        $pdo = $this->database->pdo();
        if ($pdo->inTransaction()) {
            throw new LogicException("IdempotencyService::{$operation} sở hữu transaction ngắn riêng; caller không được mở transaction.");
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $result = $work();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                try {
                    $rolledBack = $pdo->rollBack();
                } catch (Throwable $rollbackFailure) {
                    throw $this->rollbackFailed($error, $rollbackFailure);
                }
                if ($rolledBack !== true) {
                    throw $this->rollbackFailed($error, new RuntimeException('PDO::rollBack() không trả true.'));
                }
            }
            throw $error;
        }
        // Đã gửi commit: lỗi ở đây không biết đã ghi hay chưa ⇒ không rollback thêm, không retry.
        try {
            $committed = $pdo->commit();
        } catch (Throwable $commitFailure) {
            throw $this->commitOutcomeUnknown($commitFailure);
        }
        if ($committed !== true) {
            throw $this->commitOutcomeUnknown(new RuntimeException('PDO::commit() không trả true.'));
        }
        return $result;
    }

    private function commitOutcomeUnknown(Throwable $commitFailure): IdempotencyException
    {
        return IdempotencyException::of(
            IdempotencyException::COMMIT_OUTCOME_UNKNOWN,
            'Commit transaction idempotency không xác nhận được; chưa biết đã ghi hay chưa. '
                . 'KHÔNG retry và KHÔNG dùng lại connection này để phân giải.',
            ['commit_error' => $commitFailure->getMessage()],
            $commitFailure
        );
    }

    /** Rollback không xác nhận được: previous = lỗi rollback, context giữ lỗi work gốc. */
    private function rollbackFailed(Throwable $original, Throwable $rollbackFailure): IdempotencyException
    {
        return IdempotencyException::of(
            IdempotencyException::ROLLBACK_FAILED,
            'Rollback transaction idempotency không xác nhận được; KHÔNG dùng lại connection này.',
            [
                'original_class' => $original::class,
                'original_message' => $original->getMessage(),
                'original_error_info' => $original instanceof PDOException ? $original->errorInfo : null,
            ],
            $rollbackFailure
        );
    }
}
