<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PDOStatement;

/**
 * Statement của FaultInjectingPdo (F1a S2) — KHÔNG phải code production.
 *
 * PDO dựng class này qua `PDO::ATTR_STATEMENT_CLASS`, nên constructor phải non-public.
 */
final class FaultInjectingStatement extends PDOStatement
{
    protected function __construct(private FaultInjectingPdo $owner)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->owner->beforeExecute($this->queryString);
        $result = parent::execute($params);
        $this->owner->afterExecuted($this->queryString);
        return $result;
    }
}
