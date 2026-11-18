<?php

declare(strict_types=1);

namespace App\Contracts\Mail;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class MailerException extends RuntimeException
{
    private function __construct(public readonly string $reason, ?Throwable $previous)
    {
        parent::__construct('mail ' . $reason, 0, $previous);
    }

    public static function of(string $reason, ?Throwable $previous = null): self
    {
        if (!in_array($reason, ['timeout', 'rejected', 'transport'], true)) {
            throw new InvalidArgumentException('Unknown mail failure reason.');
        }

        return new self($reason, $previous);
    }
}
