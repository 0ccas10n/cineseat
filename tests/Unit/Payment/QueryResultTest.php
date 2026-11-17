<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Contracts\Payment\QueryResult;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Bằng chứng query phải có trạng thái và số tiền nhất quán trước khi vào pipeline. */
final class QueryResultTest extends TestCase
{
    public function testCapturedRequiresPositiveAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new QueryResult('captured', 0, []);
    }

    public function testNonCapturedCannotCarryCapturedAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new QueryResult('pending', 75000, []);
    }

    public function testRejectsUnknownStatus(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new QueryResult('api_success', null, []);
    }
}
