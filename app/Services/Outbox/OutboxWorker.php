<?php

declare(strict_types=1);

namespace App\Services\Outbox;

use App\Contracts\Mail\MailerException;
use App\Contracts\Mail\MailMessage;
use App\Contracts\Mailer;
use App\Core\Database;
use App\Legacy\Models\OutboxMessage;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use JsonException;
use LogicException;
use PDOException;
use RuntimeException;
use Throwable;

final class OutboxWorker
{
    private const LEASE_SECONDS = 120;
    private const BACKOFF_SECONDS = [60, 300, 900, 3600, 14400];
    private const MAX_ATTEMPTS = 6;
    private const SQL_DATETIME = 'Y-m-d H:i:s.u';

    private readonly OutboxMessage $messages;

    public function __construct(
        private readonly Database $database,
        private readonly TokenVault $tokenVault,
        private readonly Mailer $mailer,
        private readonly BookingConfirmedEmail $email
    ) {
        $this->messages = new OutboxMessage($database);
    }

    /** @return array{claimed:int,sent:int,retried:int,dead:int,lost:int} */
    public function runOnce(int $limit): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('Outbox batch limit must be between 1 and 50.');
        }

        $counts = ['claimed' => 0, 'sent' => 0, 'retried' => 0, 'dead' => 0, 'lost' => 0];
        for ($index = 0; $index < $limit; $index++) {
            $owner = bin2hex(random_bytes(16));
            $claim = $this->claim($owner);
            if ($claim === null) {
                break;
            }

            $counts['claimed']++;
            $outcome = $this->process($claim, $owner);
            $counts[$outcome]++;
        }

        return $counts;
    }

    /**
     * @return array{id:int,eventType:string,aggregateType:string,aggregateId:int,
     *               payloadCiphertext:string,keyId:string,attempts:int}|null
     */
    private function claim(string $owner): ?array
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $now = $this->dbNow();
            $row = $this->messages->lockNextDue($now->format(self::SQL_DATETIME));
            if ($row === null) {
                if ($pdo->rollBack() !== true) {
                    throw new PDOException('PDO::rollBack() returned false.');
                }
                return null;
            }

            $lease = $now->modify('+' . self::LEASE_SECONDS . ' seconds')->format(self::SQL_DATETIME);
            if ($this->messages->markClaimed($row['id'], $owner, $lease) !== 1) {
                throw new RuntimeException('Outbox claim could not be recorded.');
            }
            if ($pdo->commit() !== true) {
                throw new PDOException('PDO::commit() returned false.');
            }

            return $row;
        } catch (Throwable $error) {
            if ($pdo->inTransaction() && $pdo->rollBack() !== true) {
                throw new PDOException('PDO::rollBack() returned false.', 0, $error);
            }
            throw $error;
        }
    }

    /**
     * @param array{id:int,eventType:string,aggregateType:string,aggregateId:int,
     *              payloadCiphertext:string,keyId:string,attempts:int} $claim
     * @return 'sent'|'retried'|'dead'|'lost'
     */
    private function process(array $claim, string $owner): string
    {
        $id = $claim['id'];
        $attempts = $claim['attempts'] + 1;
        $message = $this->prepareMail($claim);
        if (is_string($message)) {
            return $this->recordFailure($id, $owner, $attempts, $message);
        }

        $now = $this->dbNow();
        $lease = $now->modify('+' . self::LEASE_SECONDS . ' seconds')->format(self::SQL_DATETIME);
        if ($this->messages->extendLease($id, $owner, $attempts, $now->format(self::SQL_DATETIME), $lease) === 0) {
            return 'lost';
        }
        if ($this->database->pdo()->inTransaction()) {
            throw new LogicException('Outbox mail must be sent outside a transaction.');
        }

        try {
            $result = $this->mailer->send($message);
        } catch (MailerException $error) {
            return $this->recordFailure($id, $owner, $attempts, 'mail_' . $error->reason);
        }

        $affected = $this->messages->markSent(
            $id,
            $owner,
            $attempts,
            $result->providerMessageId,
            $this->dbNow()->format(self::SQL_DATETIME)
        );

        return $affected === 1 ? 'sent' : 'lost';
    }

    /** @param array{eventType:string,aggregateId:int,payloadCiphertext:string,keyId:string} $claim */
    private function prepareMail(array $claim): MailMessage|string
    {
        if ($claim['eventType'] !== 'booking_confirmed') {
            return 'unsupported_event';
        }

        try {
            $json = $this->tokenVault->decrypt($claim['payloadCiphertext'], $claim['keyId']);
        } catch (TokenVaultException) {
            return 'decrypt_failed';
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'payload_invalid';
        }
        if (!is_array($payload)) {
            return 'payload_invalid';
        }

        try {
            return $this->email->build($claim['aggregateId'], $payload);
        } catch (DomainException $error) {
            $code = $error->getMessage();
            return in_array($code, [
                'decrypt_failed',
                'payload_invalid',
                'unsupported_event',
                'booking_mismatch',
                'render_failed',
                'mail_timeout',
                'mail_rejected',
                'mail_transport',
            ], true) ? $code : 'render_failed';
        }
    }

    /** @return 'retried'|'dead'|'lost' */
    private function recordFailure(int $id, string $owner, int $attempts, string $code): string
    {
        if ($attempts >= self::MAX_ATTEMPTS) {
            return $this->messages->markDead($id, $owner, $attempts, $code) === 1 ? 'dead' : 'lost';
        }

        $delay = self::BACKOFF_SECONDS[$attempts - 1];
        $availableAt = $this->dbNow()->modify("+{$delay} seconds")->format(self::SQL_DATETIME);

        return $this->messages->markRetry($id, $owner, $attempts, $availableAt, $code) === 1 ? 'retried' : 'lost';
    }

    private function dbNow(): DateTimeImmutable
    {
        $value = $this->database->pdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Outbox DB time is unavailable.');
        }

        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
