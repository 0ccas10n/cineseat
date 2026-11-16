<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

use RuntimeException;

/** Chữ ký/thông báo không tin được — ném trước mọi mutation. */
final class InvalidSignature extends RuntimeException
{
}
