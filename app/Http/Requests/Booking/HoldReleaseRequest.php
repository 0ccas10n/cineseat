<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

/** Body của `POST /api/holds/release`. */
final class HoldReleaseRequest extends VisitorFormRequest
{
    protected function parse(): array
    {
        return ['code' => $this->code($this->postValue('code'))];
    }

    public function holdCode(): string
    {
        return $this->parsed('code');
    }
}
