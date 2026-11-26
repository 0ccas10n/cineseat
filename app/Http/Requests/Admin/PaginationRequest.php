<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/** `page`/`per_page` của các API danh sách quản trị. */
final class PaginationRequest extends AdminFormRequest
{
    protected function parse(): array
    {
        return $this->pagination();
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
