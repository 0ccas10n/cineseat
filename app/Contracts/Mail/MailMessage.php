<?php

declare(strict_types=1);

namespace App\Contracts\Mail;

use InvalidArgumentException;

final class MailMessage
{
    public function __construct(
        public readonly string $toEmail,
        public readonly string $toName,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text
    ) {
        if (filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid mail recipient.');
        }
        if (strpbrk($subject, "\r\n") !== false || strpbrk($toName, "\r\n") !== false) {
            throw new InvalidArgumentException('Invalid mail header.');
        }
        if ($html === '' || $text === '') {
            throw new InvalidArgumentException('Mail bodies must be nonempty.');
        }
    }
}
