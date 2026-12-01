<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Lease idempotency không còn thuộc caller (F1a): request khác đã tiếp quản key, hoặc hàng
 * không còn `processing`. Ném trong business transaction ⇒ caller rollback toàn bộ, nên
 * resource của chủ cũ không bao giờ commit cùng completion của chủ mới.
 */
final class StaleIdempotencyLease extends RuntimeException
{
}
