<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

use RuntimeException;

/** Provider không được bật ở môi trường hiện tại hoặc chưa có adapter. */
final class UnsupportedProvider extends RuntimeException
{
    public static function of(string $provider): self
    {
        return new self("Provider không được hỗ trợ ở môi trường này: {$provider}");
    }
}
