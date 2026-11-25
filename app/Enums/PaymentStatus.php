<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case Creating = 'creating';
    case Pending = 'pending';
    case Unknown = 'unknown';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Expired = 'expired';
}
