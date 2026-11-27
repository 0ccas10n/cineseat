<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Queue\Connectors\DatabaseConnector;

/** Connector của driver `database` (đăng ký ở AppServiceProvider), dựng hàng đợi không làm mất job. */
final class DurableDatabaseConnector extends DatabaseConnector
{
    /** @param array<string,mixed> $config */
    public function connect(array $config): DurableDatabaseQueue
    {
        return new DurableDatabaseQueue(
            $this->connections->connection($config['connection'] ?? null),
            $config['table'],
            $config['queue'],
            $config['retry_after'] ?? 60,
            $config['after_commit'] ?? null
        );
    }
}
