<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Support\VerifyTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Chốt danh tính DB trước khi `verify_run.sh` được migrate và seed. */
final class VerifyTargetTest extends TestCase
{
    private const UUID = '11111111-2222-3333-4444-555555555555';

    private const IDENTITY = [
        'database_name' => 'cinema_booking_test',
        'account' => 'cinema_app@%',
        'version' => '8.4.11',
        'server_uuid' => self::UUID,
    ];

    public function test_expected_identity_passes(): void
    {
        $this->assertNull(VerifyTarget::mismatch(self::IDENTITY, self::UUID));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function mismatches(): iterable
    {
        yield 'database dev' => [['database_name' => 'cinema_booking'], self::UUID, 'cinema_booking_test'];
        yield 'database null' => [['database_name' => null], self::UUID, 'cinema_booking_test'];
        yield 'tài khoản root' => [['account' => 'root@localhost'], self::UUID, 'cinema_app@%'];
        yield 'phiên bản khác' => [['version' => '8.4.10'], self::UUID, '8.4.11'];
        yield 'server khác' => [[], '00000000-0000-0000-0000-000000000000', 'server UUID'];
        yield 'UUID rỗng' => [['server_uuid' => ''], '', 'server UUID'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('mismatches')]
    public function test_mismatch_names_the_failed_check(array $change, string $uuid, string $expected): void
    {
        $reason = VerifyTarget::mismatch(array_replace(self::IDENTITY, $change), $uuid);

        $this->assertNotNull($reason);
        $this->assertStringContainsString($expected, $reason);
    }

    public function test_missing_fields_are_refused(): void
    {
        $this->assertNotNull(VerifyTarget::mismatch([], self::UUID));
    }
}
