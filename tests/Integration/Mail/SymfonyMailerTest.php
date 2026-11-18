<?php

declare(strict_types=1);

namespace App\Tests\Integration\Mail;

use App\Contracts\Mail\MailerException;
use App\Contracts\Mail\MailMessage;
use App\Services\Mail\SymfonyMailer;
use App\Tests\Support\MailpitClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

#[Group('integration')]
final class SymfonyMailerTest extends TestCase
{
    public function testSilentServerTimesOut(): void
    {
        $server = $this->listen();
        try {
            $mailer = $this->mailer($this->socketDsn($server));
            $start = hrtime(true);
            $failure = $this->sendFailure($mailer, $this->message('silent@example.com'));
            $elapsed = (hrtime(true) - $start) / 1e9;

            self::assertInstanceOf(MailerException::class, $failure);
            self::assertSame('transport', $failure->reason);
            self::assertLessThan(3, $elapsed);
        } finally {
            fclose($server);
        }
    }

    public function testRefusedConnectionIsTransport(): void
    {
        $server = $this->listen();
        try {
            $dsn = $this->socketDsn($server);
        } finally {
            fclose($server);
        }

        $failure = $this->sendFailure($this->mailer($dsn), $this->message('refused@example.com'));
        self::assertInstanceOf(MailerException::class, $failure);
        self::assertSame('transport', $failure->reason);
        self::assertNotNull($failure->getPrevious());
    }

    public function testSendsHtmlAndTextToMailpit(): void
    {
        $client = new MailpitClient();
        $recipient = 'm5a2-' . bin2hex(random_bytes(12)) . '@example.com';
        $message = $this->message($recipient);
        self::assertSame([], $client->search($recipient));

        try {
            $result = $this->mailer('smtp://mailpit:1025')->send($message);
            $messages = $client->search($recipient);
            self::assertCount(1, $messages);
            $sent = $messages[0];
            self::assertSame($message->subject, $sent['Subject']);
            self::assertSame('cinema@example.com', $sent['From']['Address']);
            self::assertSame('Cinema Booking', $sent['From']['Name']);
            self::assertCount(1, $sent['To']);
            self::assertSame($recipient, $sent['To'][0]['Address']);
            self::assertSame($message->toName, $sent['To'][0]['Name']);
            self::assertSame($message->html, rtrim($sent['HTML'], "\r\n"));
            self::assertSame($message->text, rtrim($sent['Text'], "\r\n"));
            self::assertNotNull($result->providerMessageId);
            self::assertSame($sent['ID'], $result->providerMessageId);
        } finally {
            $client->deleteByRecipient($recipient);
        }
    }

    public function testRecipientRejectedIsRejected(): void
    {
        $client = new MailpitClient();
        $recipient = 'blocked-' . bin2hex(random_bytes(12)) . '@example.com';
        self::assertSame([], $client->search($recipient));

        try {
            $failure = $this->sendFailure($this->mailer('smtp://mailpit:1025'), $this->message($recipient));
            self::assertSame([], $client->search($recipient));
            self::assertInstanceOf(MailerException::class, $failure);
            self::assertSame('rejected', $failure->reason);
        } finally {
            $client->deleteByRecipient($recipient);
        }
    }

    /** @return resource */
    private function listen()
    {
        // Socket chỉ nghe loopback và hệ điều hành chọn cổng trống.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);

        return $server;
    }

    /** @param resource $server */
    private function socketDsn($server): string
    {
        $address = stream_socket_get_name($server, false);
        self::assertIsString($address);

        return 'smtp://' . $address;
    }

    private function mailer(string $dsn): SymfonyMailer
    {
        return SymfonyMailer::fromConfig(
            ['dsn' => $dsn, 'from_email' => 'cinema@example.com', 'timeout_seconds' => 1],
            'test',
            'Cinema Booking'
        );
    }

    private function message(string $recipient): MailMessage
    {
        return new MailMessage($recipient, 'Nguyễn An', 'Xác nhận đặt vé', '<p>Đã đặt vé.</p>', 'Đã đặt vé.');
    }

    private function sendFailure(SymfonyMailer $mailer, MailMessage $message): ?Throwable
    {
        try {
            $mailer->send($message);
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    }
}
