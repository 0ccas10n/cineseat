<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/** `uuid` của `POST /api/admin/failed-mails/retry`. */
final class FailedMailRetryRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $uuid = $this->postStrings(['uuid'])['uuid'];
        if (preg_match('/\A[A-Za-z0-9-]{1,64}\z/D', $uuid) !== 1) {
            throw new InvalidArgumentException('uuid must identify a failed job.');
        }

        return ['uuid' => $uuid];
    }

    public function failedUuid(): string
    {
        return $this->parsed('uuid');
    }
}
