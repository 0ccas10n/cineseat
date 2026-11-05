<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services;

use App\Services\HoldException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * HoldException::isClientError() (F1a S5): chỉ lỗi 4xx XÁC ĐỊNH (business tx đã rollback, không có
 * resource) mới cho controller nhả key idempotency bằng `fail()`. Lỗi hạ tầng/không xác định ⇒ false.
 */
final class HoldExceptionTest extends TestCase
{
    /** @return array<string,array{0:string,1:bool}> */
    public static function reasons(): array
    {
        return [
            'INVALID_SEATS' => [HoldException::INVALID_SEATS, true],
            'SHOWTIME_NOT_ON_SALE' => [HoldException::SHOWTIME_NOT_ON_SALE, true],
            'SEATS_UNAVAILABLE' => [HoldException::SEATS_UNAVAILABLE, true],
            'ACTIVE_HOLD_EXISTS' => [HoldException::ACTIVE_HOLD_EXISTS, true],
            'HOLD_NOT_FOUND' => [HoldException::HOLD_NOT_FOUND, true],
            'HOLD_EXPIRED' => [HoldException::HOLD_EXPIRED, true],
            'HOLD_NOT_ACTIVE' => [HoldException::HOLD_NOT_ACTIVE, true],
            'INCONSISTENT_STATE' => [HoldException::INCONSISTENT_STATE, false],
            'CALLER_TRANSACTION' => [HoldException::CALLER_TRANSACTION, false],
            'COMMIT_OUTCOME_UNKNOWN' => [HoldException::COMMIT_OUTCOME_UNKNOWN, false],
            'TRANSACTION_CLOSE_FAILED' => [HoldException::TRANSACTION_CLOSE_FAILED, false],
            'ROLLBACK_FAILED' => [HoldException::ROLLBACK_FAILED, false],
        ];
    }

    #[DataProvider('reasons')]
    public function testOnlyDefiniteReasonsAreClientErrors(string $reason, bool $expected): void
    {
        $this->assertSame($expected, HoldException::of($reason, 'x')->isClientError());
    }
}
