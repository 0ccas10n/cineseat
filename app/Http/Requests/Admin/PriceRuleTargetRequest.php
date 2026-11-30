<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `rule_id` của `POST /api/admin/price-rules/deactivate`. */
final class PriceRuleTargetRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        return ['rule_id' => $this->postPositiveInt('rule_id')];
    }

    public function ruleId(): int
    {
        return $this->parsed('rule_id');
    }
}
