<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Contracts\Mail\MailerException;
use App\Contracts\Mail\MailMessage;
use App\Contracts\Mail\MailResult;
use App\Contracts\Mailer;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

final class SymfonyMailer implements Mailer
{
    private function __construct(
        private readonly TransportInterface $transport,
        private readonly Address $from
    ) {
    }

    /** @param array<string, mixed> $mail */
    public static function fromConfig(array $mail, string $appEnv, string $fromName): self
    {
        $dsn = $mail['dsn'] ?? null;
        if ($dsn === null || $dsn === '') {
            if (!in_array($appEnv, ['dev', 'development', 'test'], true)) {
                throw new InvalidArgumentException('Thiếu cấu hình máy chủ mail.');
            }
            $dsn = 'smtp://mailpit:1025';
        }
        if (!is_string($dsn) || preg_match('~\Asmtps?://~', $dsn) !== 1) {
            throw new InvalidArgumentException('Cấu hình giao thức mail không hợp lệ.');
        }

        $from = $mail['from_email'] ?? null;
        if (!is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Địa chỉ gửi không hợp lệ.');
        }

        $timeout = $mail['timeout_seconds'] ?? null;
        if (!is_int($timeout) || $timeout < 1 || $timeout > 60) {
            throw new InvalidArgumentException('Timeout mail phải từ 1 đến 60 giây.');
        }

        try {
            $transport = Transport::fromDsn($dsn);
            $stream = $transport instanceof EsmtpTransport ? $transport->getStream() : null;
            if (!$stream instanceof SocketStream) {
                throw new InvalidArgumentException('Cấu hình transport không hợp lệ.');
            }
            // Timeout áp cho từng thao tác socket; gửi bình thường vài giây, vượt lease 120 s có thể gửi trùng (at-least-once).
            // shortcut: send() không có deadline tổng (AUTH dự phòng, reconnect sau NOOP, phản hồi nhiều dòng), dùng pcntl_alarm khi cần chặn cứng.
            $stream->setTimeout($timeout);
            $transport->setRestartThreshold(PHP_INT_MAX);

            return new self($transport, new Address($from, $fromName));
        } catch (Throwable) {
            // Exception cấu hình của thư viện có thể chứa DSN.
            throw new InvalidArgumentException('Cấu hình transport mail không hợp lệ.');
        }
    }

    public function send(MailMessage $message): MailResult
    {
        try {
            $email = (new Email())
                ->from($this->from)
                ->to(new Address($message->toEmail, $message->toName))
                ->subject($message->subject)
                ->html($message->html)
                ->text($message->text);
            $messageId = $this->transport->send($email)?->getMessageId();
        } catch (Throwable $error) {
            if ($error instanceof TransportExceptionInterface && $error->getCode() >= 500 && $error->getCode() <= 599) {
                throw MailerException::of('rejected', $error);
            }

            // Symfony không công khai trạng thái timeout của socket qua exception.
            throw MailerException::of('transport', $error);
        }

        if ($messageId !== null && mb_strlen($messageId, 'UTF-8') > 128) {
            $messageId = null;
        }

        return new MailResult($messageId);
    }
}
