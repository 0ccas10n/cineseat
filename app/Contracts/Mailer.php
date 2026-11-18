<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Contracts\Mail\MailMessage;
use App\Contracts\Mail\MailerException;
use App\Contracts\Mail\MailResult;

interface Mailer
{
    /** @throws MailerException */
    public function send(MailMessage $message): MailResult;
}
