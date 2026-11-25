<?php

declare(strict_types=1);

namespace App\Enums;

enum ShowtimeSeatStatus: string
{
    case Available = 'available';
    case Held = 'held';
    case PendingPayment = 'pending_payment';
    case Sold = 'sold';
    case Blocked = 'blocked';
}
