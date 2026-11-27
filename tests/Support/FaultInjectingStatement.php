<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PDO;
use PDOStatement;

/**
 * Statement của FaultInjectingPdo (F1a S2) — KHÔNG phải code production.
 *
 * PDO dựng class này qua `PDO::ATTR_STATEMENT_CLASS`, nên constructor phải non-public.
 */
final class FaultInjectingStatement extends PDOStatement
{
    /** @var array<int|string,mixed> giá trị đã bindValue, theo tham số */
    private array $bound = [];

    protected function __construct(private FaultInjectingPdo $owner)
    {
    }

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[$param] = $value;
        return parent::bindValue($param, $value, $type);
    }

    public function execute(?array $params = null): bool
    {
        $this->owner->beforeExecute($this->queryString, array_values($params ?? $this->bound));
        $result = parent::execute($params);
        $this->owner->afterExecuted($this->queryString);
        return $result;
    }
}
