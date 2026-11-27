<?php

declare(strict_types=1);

namespace App\Services\Mail;

use InvalidArgumentException;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

/**
 * Cổng kiểm cấu hình mail và dựng transport SMTP cho Laravel Mail (mailer `cinema`): chỉ `smtp`/`smtps`,
 * dev/test mặc định Mailpit, môi trường khác bắt buộc DSN, người gửi hợp lệ, timeout 1..60 s.
 */
final class MailSettings
{
    /** @param array<string,mixed> $mail nội dung config/cinema/mail.php */
    public static function transport(array $mail, string $appEnv): TransportInterface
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
            // Timeout áp cho từng thao tác socket; gửi bình thường vài giây, vượt `retry_after` có thể gửi trùng (at-least-once).
            // shortcut: send() không có deadline tổng (AUTH dự phòng, reconnect sau NOOP, phản hồi nhiều dòng), dùng pcntl_alarm khi cần chặn cứng.
            $stream->setTimeout($timeout);
            $transport->setRestartThreshold(PHP_INT_MAX);

            return $transport;
        } catch (Throwable) {
            // Exception cấu hình của thư viện có thể chứa DSN.
            throw new InvalidArgumentException('Cấu hình transport mail không hợp lệ.');
        }
    }
}
