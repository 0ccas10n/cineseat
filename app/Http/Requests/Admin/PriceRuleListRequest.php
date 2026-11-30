<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `?cinema_id=&page=&per_page=` của danh sách giá vé; vắng `cinema_id` thì lấy rạp đầu. */
final class PriceRuleListRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        return [
            'cinema_id' => isset($this->query->all()['cinema_id']) ? $this->queryPositiveInt('cinema_id') : null,
        ] + $this->pagination();
    }

    public function cinemaId(): ?int
    {
        return $this->parsed('cinema_id');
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
