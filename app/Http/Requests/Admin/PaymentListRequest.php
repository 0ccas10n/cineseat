<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Payment\PaymentAdminReadService;
use InvalidArgumentException;

/** `?group=review|manual|skipped&page=&per_page=` của danh sách lượt cần xử lý; mặc định `review`. */
final class PaymentListRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $group = $this->query->all()['group'] ?? 'review';
        if (!in_array($group, PaymentAdminReadService::GROUPS, true)) {
            throw new InvalidArgumentException('group is not a known list.');
        }

        return ['group' => $group] + $this->pagination();
    }

    public function group(): string
    {
        return $this->parsed('group');
    }

    public function page(): int
    {
        return $this->parsed('page');
    }

    public function perPage(): int
    {
        return $this->parsed('per_page');
    }
}
