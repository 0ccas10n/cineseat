<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Contracts\Mail\MailMessage;
use App\Contracts\Mail\MailerException;
use App\Contracts\Mail\MailResult;
use App\Contracts\Mailer;
use Closure;
use InvalidArgumentException;

final class FakeMailer implements Mailer
{
    /** @var list<MailMessage> */
    public array $sent = [];

    private int $sentCount = 0;
    private int $failuresRemaining = 0;
    private string $failureReason = 'transport';
    private ?Closure $hook = null;

    public function failNext(int $times, string $reason): void
    {
        if ($times < 0) {
            throw new InvalidArgumentException('Mail failure count cannot be negative.');
        }
        MailerException::of($reason);
        $this->failuresRemaining = $times;
        $this->failureReason = $reason;
    }

    /** @param (Closure(MailMessage): void)|null $hook */
    public function onSend(?Closure $hook): void
    {
        $this->hook = $hook;
    }

    public function send(MailMessage $message): MailResult
    {
        if ($this->hook !== null) {
            ($this->hook)($message);
        }
        if ($this->failuresRemaining > 0) {
            $this->failuresRemaining--;
            throw MailerException::of($this->failureReason);
        }

        $this->sent[] = $message;

        return new MailResult('fake-' . ++$this->sentCount);
    }
}
