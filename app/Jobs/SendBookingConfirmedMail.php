<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\BookingMailFailed;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Outbox\BookingConfirmedEmail;
use DomainException;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use JsonException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Gửi email xác nhận đơn. Payload job chỉ mang ciphertext của TokenVault (raw token không nằm rõ trong
 * `jobs`/`failed_jobs`). Gửi là at-least-once: mail đã đi mà job chưa kịp xóa thì sẽ gửi lại.
 *
 * Mọi lỗi ra khỏi `handle()` là `BookingMailFailed` chỉ mang mã lý do, không kèm exception gốc, vì
 * `failed_jobs.exception` và log chép nguyên chuỗi lỗi (có thể chứa email, token, DSN).
 */
final class SendBookingConfirmedMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public function __construct(
        public readonly int $bookingId,
        public readonly string $payload,
        public readonly string $keyId
    ) {
    }

    /** @return list<int> giãn cách giữa các lần thử (giây), như outbox cũ */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 14400];
    }

    public function handle(): void
    {
        // Dựng bên trong `try`: cấu hình khóa hoặc mail sai cũng chỉ lộ mã lý do.
        $vault = $this->guard('mail_config', static fn (): TokenVault => app(TokenVault::class));
        $mailer = $this->guard('mail_config', static function (): Mailer {
            $mailer = app('mail.manager')->mailer();
            $mailer->getSymfonyTransport();

            return $mailer;
        });
        try {
            $json = $vault->decrypt((string) base64_decode($this->payload, true), $this->keyId);
        } catch (TokenVaultException) {
            throw new BookingMailFailed(BookingMailFailed::DECRYPT_FAILED);
        }
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BookingMailFailed(BookingMailFailed::PAYLOAD_INVALID);
        }
        if (!is_array($data)) {
            throw new BookingMailFailed(BookingMailFailed::PAYLOAD_INVALID);
        }
        try {
            $mail = app(BookingConfirmedEmail::class)->build($this->bookingId, $data);
        } catch (DomainException $e) {
            throw new BookingMailFailed($e->getMessage());
        } catch (Throwable) {
            throw new BookingMailFailed(BookingMailFailed::STORAGE_FAILURE);
        }
        try {
            $mailer->send($mail);
        } catch (Throwable $e) {
            $rejected = $e instanceof TransportExceptionInterface && $e->getCode() >= 500 && $e->getCode() <= 599;
            throw new BookingMailFailed($rejected ? BookingMailFailed::MAIL_REJECTED : BookingMailFailed::MAIL_TRANSPORT);
        }
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function guard(string $reason, callable $work): mixed
    {
        try {
            return $work();
        } catch (Throwable) {
            throw new BookingMailFailed($reason);
        }
    }
}
