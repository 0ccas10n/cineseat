<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Lỗi gửi email xác nhận, chỉ mang mã lý do an toàn để ghi vào `failed_jobs` và log. */
final class BookingMailFailed extends RuntimeException
{
    public const DECRYPT_FAILED = 'decrypt_failed';
    public const PAYLOAD_INVALID = 'payload_invalid';
    public const BOOKING_MISMATCH = 'booking_mismatch';
    public const RENDER_FAILED = 'render_failed';
    public const STORAGE_FAILURE = 'storage_failure';
    public const MAIL_CONFIG = 'mail_config';
    public const MAIL_REJECTED = 'mail_rejected';
    public const MAIL_TRANSPORT = 'mail_transport';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('booking mail ' . $reason);
    }
}
