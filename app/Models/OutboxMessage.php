<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** OutboxMessage (M2b, TASKS 9.9) — hàng chờ gửi (`OutboxWriter`); worker gửi là M5a. */
final class OutboxMessage extends Model
{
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
}
