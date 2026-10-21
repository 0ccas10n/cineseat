<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services;

use App\Services\Auth\TooManyRequestsException;
use App\Services\RateLimitService;
use PHPUnit\Framework\TestCase;

/**
 * Unit test cho logic THUẦN của RateLimitService (canonical IP, email_ip key).
 *
 * Policy của repo: "Unit mock không là bằng chứng thay đổi DB" — mọi thứ
 * liên quan DB (quota, rollback, transaction, concurrency) thuộc
 * `tests/Integration/Auth/RateLimitTest.php` chạy MySQL thật.
 *
 * @group unit
 */
final class RateLimitServiceTest extends TestCase
{
    // ---- canonicalizeIp: IPv4 ----

    public function testCanonicalizeIpKeepsPlainIpv4(): void
    {
        $this->assertSame('192.168.1.100', RateLimitService::canonicalizeIp('192.168.1.100'));
        $this->assertSame('203.0.113.9', RateLimitService::canonicalizeIp('203.0.113.9'));
    }

    public function testCanonicalizeIpRejectsIpv4WithLeadingZerosOrSpacesInside(): void
    {
        // Chuỗi không phải IP hợp lệ → null, KHÔNG đoán.
        $this->assertNull(RateLimitService::canonicalizeIp('192.168.001.100'));
    }

    // ---- canonicalizeIp: IPv4-mapped IPv6 ----

    public function testCanonicalizeIpMapsIpv4MappedIpv6ToIpv4(): void
    {
        $this->assertSame(
            '192.168.1.100',
            RateLimitService::canonicalizeIp('::ffff:192.168.1.100')
        );
    }

    public function testCanonicalizeIpMapsHexMappedIpv6ToIpv4(): void
    {
        // ::ffff:c0a8:0164 = ::ffff:192.168.1.100 — cùng bucket với dạng dotted.
        $this->assertSame(
            '192.168.1.100',
            RateLimitService::canonicalizeIp('::ffff:c0a8:0164')
        );
    }

    public function testCanonicalizeIpMapsUppercaseMappedPrefix(): void
    {
        $this->assertSame(
            '192.168.1.100',
            RateLimitService::canonicalizeIp('::FFFF:192.168.1.100')
        );
    }

    // ---- canonicalizeIp: native IPv6 ----

    public function testCanonicalizeIpKeepsNativeIpv6(): void
    {
        $this->assertSame(
            '2001:db8::1',
            RateLimitService::canonicalizeIp('2001:db8::1')
        );
    }

    public function testCanonicalizeIpDoesNotCollapseDistinctIpv6(): void
    {
        // 2001:db8::1 và 2001:db8::2 là 2 client khác nhau, không được gộp.
        $this->assertNotSame(
            RateLimitService::canonicalizeIp('2001:db8::1'),
            RateLimitService::canonicalizeIp('2001:db8::2')
        );
    }

    public function testCanonicalizeIpDoesNotAggregateIpv4BySubnet(): void
    {
        // Full IP, không /24 — 192.168.1.10 và 192.168.1.200 là 2 bucket.
        $this->assertNotSame(
            RateLimitService::canonicalizeIp('192.168.1.10'),
            RateLimitService::canonicalizeIp('192.168.1.200')
        );
    }

    // ---- canonicalizeIp: invalid / missing ----

    public function testCanonicalizeIpReturnsNullForMissingIp(): void
    {
        $this->assertNull(RateLimitService::canonicalizeIp(null));
    }

    public function testCanonicalizeIpReturnsNullForEmptyIp(): void
    {
        $this->assertNull(RateLimitService::canonicalizeIp(''));
        $this->assertNull(RateLimitService::canonicalizeIp('   '));
    }

    public function testCanonicalizeIpReturnsNullForGarbageIp(): void
    {
        foreach (['not-an-ip', '999.999.999.999', '::ffff:not-an-ip', '1.2.3', '<script>'] as $bad) {
            $this->assertNull(
                RateLimitService::canonicalizeIp($bad),
                "IP không hợp lệ phải ra null: {$bad}"
            );
        }
    }

    // ---- emailIpKey ----

    public function testEmailIpKeyIsNullForEmptyEmail(): void
    {
        $this->assertNull(RateLimitService::emailIpKey('', '192.168.1.100'));
        $this->assertNull(RateLimitService::emailIpKey('   ', '192.168.1.100'));
    }

    public function testEmailIpKeyNormalizesEmailConsistently(): void
    {
        $a = RateLimitService::emailIpKey('  User@Example.COM ', '192.168.1.100');
        $b = RateLimitService::emailIpKey('user@example.com', '192.168.1.100');
        $this->assertSame($a, $b, 'Email phải normalize giống User::normalizeEmail');
    }

    public function testEmailIpKeyHashesInvalidButNonEmptyEmail(): void
    {
        $key = RateLimitService::emailIpKey('not-an-email', '192.168.1.100');
        $this->assertNotNull($key);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $key);
    }

    public function testEmailIpKeyDiffersPerIp(): void
    {
        $a = RateLimitService::emailIpKey('user@example.com', '192.168.1.100');
        $b = RateLimitService::emailIpKey('user@example.com', '192.168.1.101');
        $this->assertNotSame($a, $b);
    }

    public function testEmailIpKeyDoesNotLeakEmailInPlaintext(): void
    {
        $key = RateLimitService::emailIpKey('user@example.com', '192.168.1.100');
        $this->assertStringNotContainsString('user', (string) $key);
    }

    // ---- TooManyRequestsException ----

    public function testTooManyRequestsExceptionExposesStatusAndRetryAfter(): void
    {
        $e = new TooManyRequestsException(120);
        $this->assertSame(429, $e->statusCode());
        $this->assertSame(120, $e->retryAfter);
        $this->assertSame(['Retry-After' => '120'], $e->retryAfterHeaders());
    }
}