<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services;

use App\Services\AttemptLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * AttemptLimiter::canonicalizeIp() quyết định bucket per-IP và per-email-IP (B-02, port từ
 * RateLimitServiceTest cũ): IPv4-mapped phải trùng bucket IPv4, IP thiếu hoặc sai thì null.
 */
final class AttemptLimiterTest extends TestCase
{
    /** @return array<string,array{0:?string,1:?string}> */
    public static function addresses(): array
    {
        return [
            'ipv4' => ['192.168.1.100', '192.168.1.100'],
            'ipv4-mapped dạng chấm' => ['::ffff:192.168.1.100', '192.168.1.100'],
            'ipv4-mapped dạng hex' => ['::ffff:c0a8:0164', '192.168.1.100'],
            'ipv4-mapped viết hoa' => ['::FFFF:192.168.1.100', '192.168.1.100'],
            'ipv6' => ['2001:db8::1', '2001:db8::1'],
            'ipv6 dạng đầy đủ rút gọn về một bucket' => ['2001:0DB8:0000:0000:0000:0000:0000:0001', '2001:db8::1'],
            'thiếu' => [null, null],
            'rỗng' => ['', null],
            'chỉ khoảng trắng' => ['   ', null],
            'ipv4 có số 0 đầu' => ['192.168.001.100', null],
            'chữ' => ['not-an-ip', null],
            'ngoài miền' => ['999.999.999.999', null],
            'mapped rác' => ['::ffff:not-an-ip', null],
            'thiếu octet' => ['1.2.3', null],
            'kèm port' => ['192.168.1.100:8080', null],
            'html' => ['<script>', null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_canonicalize_ip(?string $raw, ?string $expected): void
    {
        self::assertSame($expected, AttemptLimiter::canonicalizeIp($raw));
    }

    public function test_distinct_clients_keep_distinct_buckets(): void
    {
        // Giữ full IP: không gộp theo subnet IPv4, không gộp hai địa chỉ IPv6 khác nhau.
        self::assertNotSame(AttemptLimiter::canonicalizeIp('192.168.1.10'), AttemptLimiter::canonicalizeIp('192.168.1.200'));
        self::assertNotSame(AttemptLimiter::canonicalizeIp('2001:db8::1'), AttemptLimiter::canonicalizeIp('2001:db8::2'));
    }
}
