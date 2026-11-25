<?php

declare(strict_types=1);

namespace App\Enums;

enum ShowtimeStatus: string
{
    case Draft = 'draft';
    case Open = 'open';
    case Closed = 'closed';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
}
