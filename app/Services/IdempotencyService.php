<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\OwnedTransaction;
use App\Database\TransactionCleanupFailed;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use Throwable;

/**
 * Idempotency HTTP nguyên tử có lease + fencing token (F1a, TASKS 13.1;
 * docs/plans/2026-11-04-f1a-idempotency-lease.md) trên bảng `idempotency_keys`.
 *
 * `claim()` chạy trong transaction ngắn riêng, commit TRƯỚC business transaction của
 * caller. Hàng mới mang `lease_token` 16 byte ngẫu nhiên và `lease_until` = DB now + 30 s;
 * chỉ người cầm token hiện tại mới hoàn tất được hàng đó. Mọi mốc thời gian dùng
 * `UTC_TIMESTAMP(6)` của DB, không dùng đồng hồ PHP.
 */
final class IdempotencyService
{
    public const LEASE_SECONDS = 30;
    public const TTL_SECONDS = 86400;
    public const KEY_PATTERN = '/\A[A-Za-z0-9_-]{8,128}\z/D';

    public function __construct(private readonly Connection $connection)
    {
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
            $id = $this->upsertProcessing(
                hash('sha256', $actorScope, true),
                $route,
                hash('sha256', $key, true),
                $requestHash,
                $leaseToken
            );

            return $this->decide($id, $this->lockById($id), $requestHash, $leaseToken);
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
            $this->acquired($this->resetExpired($id, $requestHash, $leaseToken), $id);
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
            $this->acquired($this->reclaimFailed($id, $leaseToken), $id);
            return IdempotencyClaim::claimed($id, $leaseToken);
        }
        if ($row['lease_until'] !== null && (string) $row['lease_until'] > $now) {
            return IdempotencyClaim::inProgress();
        }
        // Lease hết (hoặc NULL): tiếp quản bằng token mới; `<=>` khớp cả token cũ NULL.
        $this->acquired($this->takeOver($id, $row['lease_token'], $leaseToken), $id);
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
     * phải rollback toàn bộ. Lease đã hết hạn mà token chưa bị thay thì vẫn hoàn tất được.
     */
    public function complete(Connection $tx, int $id, string $leaseToken, string $resourceType, int $resourceId, int $httpStatus): void
    {
        // Khác connection hoặc ngoài tx thì completion không cùng commit với resource.
        $pdo = $tx->getRawPdo();
        if ($tx !== $this->connection || !$pdo instanceof PDO || !$pdo->inTransaction()) {
            throw new LogicException('complete() phải chạy trong business transaction đang mở trên cùng connection của service.');
        }
        try {
            $completed = $this->connection->affectingStatement(
                "UPDATE idempotency_keys
                 SET status = 'completed', resource_type = ?, resource_id = ?, http_status = ?,
                     lease_token = NULL, updated_at = UTC_TIMESTAMP(6)
                 WHERE id = ? AND status = 'processing' AND lease_token = ?",
                [$resourceType, $resourceId, $httpStatus, $id, $leaseToken]
            );
        } catch (QueryException $e) {
            throw self::driverError($e);
        }
        if ($completed !== 1) {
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
            $failed = $this->connection->affectingStatement(
                "UPDATE idempotency_keys
                 SET status = 'failed', http_status = ?, lease_token = NULL, updated_at = UTC_TIMESTAMP(6)
                 WHERE id = ? AND status = 'processing' AND lease_token = ?",
                [$httpStatus, $id, $leaseToken]
            );
            if ($failed !== 1) {
                throw new StaleIdempotencyLease("Lease idempotency {$id} không còn thuộc caller; không đánh dấu failed.");
            }
        });
    }

    /**
     * Chèn hàng `processing` mới; nếu (actor, route, key) đã có thì không đổi gì và trả id hàng cũ
     * (`LAST_INSERT_ID(id)`). IODKU lấy X-lock trực tiếp trên hàng trùng, không qua S-lock rồi nâng cấp.
     * Caller phân biệt "vừa chèn" bằng `lease_token`, không dựa rowCount (phụ thuộc `MYSQL_ATTR_FOUND_ROWS`).
     */
    private function upsertProcessing(
        string $actorScopeHash,
        string $route,
        string $keyHash,
        string $requestHash,
        string $leaseToken
    ): int {
        $this->connection->statement(
            "INSERT INTO idempotency_keys (actor_scope_hash, route, key_hash, request_hash, status,
                                           lease_until, lease_token, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'processing',
                     UTC_TIMESTAMP(6) + INTERVAL ? SECOND, ?, UTC_TIMESTAMP(6) + INTERVAL ? SECOND,
                     UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            [$actorScopeHash, $route, $keyHash, $requestHash, self::LEASE_SECONDS, $leaseToken, self::TTL_SECONDS]
        );

        return (int) $this->connection->getPdo()->lastInsertId();
    }

    /**
     * Khóa hàng theo id, kèm `db_now` đọc trong cùng câu để quyết định lease/TTL.
     *
     * @return array<string,mixed>|null
     */
    private function lockById(int $id): ?array
    {
        $row = $this->connection->table('idempotency_keys')
            ->select([
                'id', 'actor_scope_hash', 'route', 'key_hash', 'request_hash', 'status', 'resource_type',
                'resource_id', 'lease_until', 'lease_token', 'expires_at', 'http_status', 'created_at', 'updated_at',
            ])
            ->selectRaw('UTC_TIMESTAMP(6) AS db_now')
            ->where('id', $id)
            ->lockForUpdate()
            ->first();

        return $row === null ? null : (array) $row;
    }

    /** Key quá TTL: đặt lại như claim mới — hash mới, resource/http NULL, token + lease + TTL mới. */
    private function resetExpired(int $id, string $requestHash, string $newToken): int
    {
        return $this->connection->affectingStatement(
            "UPDATE idempotency_keys
             SET request_hash = ?, status = 'processing', resource_type = NULL, resource_id = NULL,
                 http_status = NULL, lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL ? SECOND,
                 expires_at = UTC_TIMESTAMP(6) + INTERVAL ? SECOND, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND expires_at <= UTC_TIMESTAMP(6)",
            [$requestHash, $newToken, self::LEASE_SECONDS, self::TTL_SECONDS, $id]
        );
    }

    /** Tiếp quản lease `processing` đã hết hạn: token + lease mới, giữ TTL; điều kiện token cũ và lease hết hạn. */
    private function takeOver(int $id, ?string $oldToken, string $newToken): int
    {
        return $this->connection->affectingStatement(
            "UPDATE idempotency_keys
             SET lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL ? SECOND, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = 'processing' AND lease_token <=> ?
               AND (lease_until IS NULL OR lease_until <= UTC_TIMESTAMP(6))",
            [$newToken, self::LEASE_SECONDS, $id, $oldToken]
        );
    }

    /** `failed` → `processing` với token + lease mới (D2), giữ request_hash và TTL. */
    private function reclaimFailed(int $id, string $newToken): int
    {
        return $this->connection->affectingStatement(
            "UPDATE idempotency_keys
             SET status = 'processing', lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL ? SECOND,
                 http_status = NULL, updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = 'failed'",
            [$newToken, self::LEASE_SECONDS, $id]
        );
    }

    /**
     * Transaction ngắn của claim/fail, chạy đúng một lần, không retry. Caller đang mở tx ⇒ LogicException
     * trước khi chạm DB. Work ném lỗi ⇒ rollback đúng một lần nếu transaction còn mở (DB đã tự rollback
     * thì chỉ bỏ connection) rồi ném lại nguyên lỗi; rollback hỏng ⇒ ROLLBACK_FAILED. Commit hỏng ⇒
     * COMMIT_OUTCOME_UNKNOWN. Mọi đường lỗi trả connection về level 0.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function shortTransaction(string $operation, callable $work): mixed
    {
        if (OwnedTransaction::callerHasTransaction($this->connection)) {
            throw new LogicException("IdempotencyService::{$operation} sở hữu transaction ngắn riêng; caller không được mở transaction.");
        }
        try {
            $pdo = OwnedTransaction::begin($this->connection);
        } catch (TransactionCleanupFailed $cleanup) {
            throw $this->rollbackFailed($cleanup->original, $cleanup->getPrevious() ?? $cleanup);
        }
        try {
            $result = $work();
        } catch (Throwable $error) {
            $error = self::driverError($error);
            try {
                OwnedTransaction::rollBack($this->connection, $pdo);
            } catch (Throwable $rollbackFailure) {
                throw $this->rollbackFailed($error, $rollbackFailure);
            }
            throw $error;
        }
        // Đã gửi commit: lỗi ở đây không biết đã ghi hay chưa ⇒ không rollback thêm, không retry.
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable $commitFailure) {
            throw $this->commitOutcomeUnknown($commitFailure);
        }

        return $result;
    }

    /**
     * QueryException của Laravel chèn SQL và binding (token, hash) vào message, mà caller cũ chép message
     * vào lỗi nghiệp vụ và context: trả lỗi driver bên trong như bản PDO trước đây.
     */
    private static function driverError(Throwable $error): Throwable
    {
        return $error instanceof QueryException ? ($error->getPrevious() ?? $error) : $error;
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
