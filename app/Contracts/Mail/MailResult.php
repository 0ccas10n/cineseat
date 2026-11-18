<?php

declare(strict_types=1);

namespace App\Contracts\Mail;

use InvalidArgumentException;

final class MailResult
{
    public function __construct(public readonly ?string $providerMessageId)
    {
        if ($providerMessageId !== null && mb_strlen($providerMessageId, 'UTF-8') > 128) {
            throw new InvalidArgumentException('Mail provider message ID exceeds 128 characters.');
        }
    }
}
