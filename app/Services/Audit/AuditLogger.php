<?php

declare(strict_types=1);

namespace App\Services\Audit;

use InvalidArgumentException;
use JsonException;
use LogicException;
use PDO;

/**
 * AuditLogger — ghi `audit_logs` append-only trong transaction CỦA CALLER (F1b).
 *
 * - Không begin/commit/rollback; thiếu transaction ⇒ LogicException trước mọi SQL.
 * - Validation và redaction chạy trước INSERT; lỗi ⇒ exception, không chạy SQL.
 * - INSERT lỗi ⇒ PDOException nổi nguyên lên để caller rollback cả thay đổi nghiệp vụ (fail-closed).
 * - Thứ tự khoá: gọi sau các câu khoá nghiệp vụ và TRƯỚC IdempotencyService::complete()
 *   (complete là câu ghi cuối của business tx theo F1a). INSERT lấy shared lock FK trên `users`
 *   của actor; tx có cập nhật chính dòng user đó cần xem lại thứ tự.
 *
 * shortcut: chưa có consumer production và allowlist do caller truyền, consumer đầu tiên (M2/M5c) thêm allowlist của mình.
 */
final class AuditLogger
{
    private const ACTION_PATTERN = '/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*\z/';
    private const ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/';

    /**
     * @param array<string, list<string>> $fieldAllowlist entity_type → field top-level được ghi
     */
    public function __construct(
        private readonly array $fieldAllowlist,
        private readonly AuditRedactor $redactor = new AuditRedactor(),
    ) {
    }

    /**
     * Ghi một dòng audit trong transaction đang mở của caller.
     *
     * @param array<string|int,mixed>|null $beforeSafe
     * @param array<string|int,mixed>|null $afterSafe
     * @throws LogicException           $tx không trong transaction
     * @throws InvalidArgumentException đầu vào sai (không chạy SQL)
     * @throws \PDOException            INSERT lỗi
     */
    public function record(
        PDO $tx,
        AuditActor $actor,
        string $action,
        string $entityType,
        int $entityId,
        ?array $beforeSafe,
        ?array $afterSafe,
    ): void {
        if (!$tx->inTransaction()) {
            throw new LogicException('AuditLogger::record requires the caller transaction');
        }
        if (strlen($action) > 64 || preg_match(self::ACTION_PATTERN, $action) !== 1) {
            throw new InvalidArgumentException('invalid audit action');
        }
        if (preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
            throw new InvalidArgumentException('invalid audit entity type');
        }
        if ($entityId <= 0) {
            throw new InvalidArgumentException('audit entity id must be positive');
        }
        $allowed = $this->fieldAllowlist[$entityType] ?? null;
        if (!is_array($allowed)) {
            throw new InvalidArgumentException('no audit field allowlist for entity type');
        }

        $before = $this->encode($this->redactor->redact($beforeSafe, $allowed));
        $after = $this->encode($this->redactor->redact($afterSafe, $allowed));

        $tx->prepare(
            'INSERT INTO audit_logs
                (actor_user_id, actor_kind, action, entity_type, entity_id,
                 before_safe, after_safe, request_id, ip_truncated, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))'
        )->execute([
            $actor->userId,
            $actor->kind,
            $action,
            $entityType,
            $entityId,
            $before,
            $after,
            $actor->requestId,
            $actor->ipTruncated,
        ]);
    }

    /** @param array<string|int,mixed>|null $data */
    private function encode(?array $data): ?string
    {
        if ($data === null) {
            return null;
        }
        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new InvalidArgumentException('audit data is not JSON encodable');
        }
    }
}
