<?php

declare(strict_types=1);

namespace App\Contracts\Payment;

/**
 * Cổng giới hạn tần suất hỏi lại. Cổng không implement được hỏi ngay khi đến lượt và hỏi lại sau 30 giây.
 */
interface PacesQueries
{
    /** Chờ bao lâu kể từ khi tạo lượt mới hỏi lần đầu. */
    public function firstQueryDelaySeconds(): int;

    public function requeryDelaySeconds(): int;
}
