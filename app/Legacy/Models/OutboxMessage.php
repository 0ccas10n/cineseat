<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** OutboxMessage (M2b, TASKS 9.9) — hàng chờ gửi (`OutboxWriter`); worker gửi là M5a. */
final class OutboxMessage extends Model
{
    private const FENCE = "WHERE id = ? AND status = 'processing' AND locked_by = ? AND attempts = ?";

    /**
     * @param array{eventType:string,aggregateType:string,aggregateId:int,dedupeKey:string,
     *              payloadCiphertext:string,keyId:string,now:string} $row
     */
    public function insert(array $row): int
    {
        $this->execute(
            "INSERT INTO outbox_messages (event_type, aggregate_type, aggregate_id, dedupe_key,
                    payload_ciphertext, key_id, status, available_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?)",
            [
                $row['eventType'], $row['aggregateType'], $row['aggregateId'], $row['dedupeKey'],
                $row['payloadCiphertext'], $row['keyId'], $row['now'], $row['now'],
            ]
        );
        return (int) $this->lastInsertId();
    }

    /**
     * @return array{id:int,eventType:string,aggregateType:string,aggregateId:int,
     *               payloadCiphertext:string,keyId:string,attempts:int}|null
     */
    public function lockNextDue(string $now): ?array
    {
        if (!$this->pdo()->inTransaction()) {
            throw new \LogicException('Outbox claim requires a transaction.');
        }

        $availableAt = null;
        $id = null;
        do {
            // Tách bước sắp xếp khỏi khóa để MySQL không khóa cả các dòng phải sắp xếp.
            $candidate = $this->fetchOne(
                "SELECT id, available_at FROM outbox_messages
                 WHERE ((status = 'pending' AND available_at <= ?)
                     OR (status = 'processing' AND locked_until <= ?))
                   AND (? IS NULL OR (available_at, id) > (?, ?))
                 ORDER BY available_at, id LIMIT 1",
                [$now, $now, $availableAt, $availableAt, $id]
            );
            if ($candidate === null) {
                return null;
            }

            $id = (int) $candidate['id'];
            $availableAt = $candidate['available_at'];
            $row = $this->fetchOne(
                "SELECT id, event_type, aggregate_type, aggregate_id, payload_ciphertext, key_id, attempts
                 FROM outbox_messages
                 WHERE id = ? AND available_at = ?
                   AND ((status = 'pending' AND available_at <= ?)
                     OR (status = 'processing' AND locked_until <= ?))
                 FOR UPDATE SKIP LOCKED",
                [$id, $availableAt, $now, $now]
            );
        } while ($row === null);

        return [
            'id' => (int) $row['id'],
            'eventType' => $row['event_type'],
            'aggregateType' => $row['aggregate_type'],
            'aggregateId' => (int) $row['aggregate_id'],
            'payloadCiphertext' => $row['payload_ciphertext'],
            'keyId' => $row['key_id'],
            'attempts' => (int) $row['attempts'],
        ];
    }

    public function markClaimed(int $id, string $owner, string $leaseUntil): int
    {
        return $this->execute(
            "UPDATE outbox_messages
             SET status = 'processing', locked_by = ?, locked_until = ?, attempts = attempts + 1
             WHERE id = ?",
            [$owner, $leaseUntil, $id]
        );
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM outbox_messages WHERE id = ?', [$id]);
    }

    public function extendLease(int $id, string $owner, int $attempts, string $now, string $leaseUntil): int
    {
        return $this->execute(
            'UPDATE outbox_messages SET locked_until = ? ' . self::FENCE . ' AND locked_until > ?',
            [$leaseUntil, $id, $owner, $attempts, $now]
        );
    }

    public function markSent(int $id, string $owner, int $attempts, ?string $providerMessageId, string $now): int
    {
        return $this->execute(
            "UPDATE outbox_messages SET status = 'sent', sent_at = ?, provider_message_id = ?,
                    locked_by = NULL, locked_until = NULL, last_error = NULL " . self::FENCE,
            [$now, $providerMessageId, $id, $owner, $attempts]
        );
    }

    public function markRetry(int $id, string $owner, int $attempts, string $availableAt, string $errorCode): int
    {
        return $this->execute(
            "UPDATE outbox_messages SET status = 'pending', available_at = ?, last_error = ?,
                    locked_by = NULL, locked_until = NULL " . self::FENCE,
            [$availableAt, $errorCode, $id, $owner, $attempts]
        );
    }

    public function markDead(int $id, string $owner, int $attempts, string $errorCode): int
    {
        return $this->execute(
            "UPDATE outbox_messages SET status = 'dead', last_error = ?,
                    locked_by = NULL, locked_until = NULL " . self::FENCE,
            [$errorCode, $id, $owner, $attempts]
        );
    }
}
