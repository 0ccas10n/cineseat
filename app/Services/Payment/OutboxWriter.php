<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Database\Connection;
use App\Services\Crypto\TokenVault;
use JsonException;

/**
 * Ghi hàng chờ gửi (outbox) trong CÙNG transaction với confirm (M2b) — payload mã hóa, worker
 * gửi (M5a) chỉ giải mã, không phát token mới.
 */
final class OutboxWriter
{
    private readonly PaymentRecordQueries $records;

    public function __construct(
        Connection $connection,
        private readonly TokenVault $tokenVault
    ) {
        $this->records = new PaymentRecordQueries($connection);
    }

    /** @param array<string,mixed> $payload */
    public function enqueue(
        string $eventType,
        string $aggregateType,
        int $aggregateId,
        string $dedupeKey,
        array $payload,
        string $now
    ): void {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw PaymentException::of(
                PaymentException::INCONSISTENT_STATE,
                'Không encode được payload outbox.',
                [],
                $e
            );
        }
        ['ciphertext' => $ciphertext, 'keyId' => $keyId] = $this->tokenVault->encrypt($json);

        $this->records->insertOutbox([
            'eventType' => $eventType,
            'aggregateType' => $aggregateType,
            'aggregateId' => $aggregateId,
            'dedupeKey' => $dedupeKey,
            'payloadCiphertext' => $ciphertext,
            'keyId' => $keyId,
            'now' => $now,
        ]);
    }
}
