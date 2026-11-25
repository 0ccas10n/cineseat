<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Core\Database;
use App\Legacy\Models\OutboxMessage;
use App\Services\Crypto\TokenVault;
use JsonException;

/**
 * Ghi hàng chờ gửi (outbox) trong CÙNG transaction với confirm (M2b) — payload mã hóa, worker
 * gửi (M5a) chỉ giải mã, không phát token mới.
 *
 * Nhận `Database` ở constructor (D4, plan M2b) — không nhận `PDO $tx` riêng.
 */
final class OutboxWriter
{
    private readonly OutboxMessage $messages;

    public function __construct(
        Database $database,
        private readonly TokenVault $tokenVault
    ) {
        $this->messages = new OutboxMessage($database);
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

        $this->messages->insert([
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
