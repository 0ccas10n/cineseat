<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;

/** Email xác nhận đặt vé (HTML và text). Dữ liệu đã được `BookingConfirmedEmail` kiểm và định dạng sẵn. */
final class BookingConfirmed extends Mailable
{
    private const HTML_VIEW = 'mail.booking-confirmed-html';
    private const TEXT_VIEW = 'mail.booking-confirmed-text';

    /** @param array<string,mixed> $details biến của hai view */
    public function __construct(
        public readonly string $toEmail,
        public readonly string $toName,
        public readonly array $details,
        private readonly string $appName
    ) {
        if (filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid mail recipient.');
        }
        if (strpbrk($appName, "\r\n") !== false || strpbrk($toName, "\r\n") !== false) {
            throw new InvalidArgumentException('Invalid mail header.');
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            to: [new Address($this->toEmail, $this->toName)],
            subject: 'Xác nhận đặt vé - ' . $this->appName
        );
    }

    public function content(): Content
    {
        return new Content(view: self::HTML_VIEW, text: self::TEXT_VIEW, with: $this->details);
    }

    public function htmlBody(): string
    {
        return view(self::HTML_VIEW, $this->details)->render();
    }

    public function textBody(): string
    {
        return view(self::TEXT_VIEW, $this->details)->render();
    }
}
