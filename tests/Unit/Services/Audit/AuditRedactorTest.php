<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services\Audit;

use App\Services\Audit\AuditRedactor;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @group unit
 *
 * AuditRedactor (F1b): allowlist top-level → denylist thắng ở mọi cấp → che email/phone →
 * cắt chuỗi dài → chặn kiểu không mã hoá an toàn được.
 */
final class AuditRedactorTest extends TestCase
{
    private AuditRedactor $redactor;

    protected function setUp(): void
    {
        $this->redactor = new AuditRedactor();
    }

    public function testNullStaysNull(): void
    {
        $this->assertNull($this->redactor->redact(null, ['title']));
    }

    public function testFieldsOutsideAllowlistAreDropped(): void
    {
        $this->assertSame(
            ['title' => 'Dune', 'status' => 'published'],
            $this->redactor->redact(
                ['title' => 'Dune', 'status' => 'published', 'internal_note' => 'x', 'id' => 5],
                ['title', 'status']
            )
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sensitiveKeys(): iterable
    {
        foreach ([
            'password', 'Password', 'new_password', 'token', 'csrf_token', 'vnp_SecureHash',
            'signature', 'qr_token_hash', 'payment_url_ciphertext', 'Authorization', 'api-key',
            'client_secret', 'cookie', 'otp', 'passwd',
        ] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('sensitiveKeys')]
    public function testDenylistWinsOverAllowlistAtTopLevel(string $key): void
    {
        $this->assertSame(
            [$key => '[REDACTED]'],
            $this->redactor->redact([$key => 'sentinel-value'], [$key])
        );
    }

    #[DataProvider('sensitiveKeys')]
    public function testDenylistAppliesInsideNestedArrays(string $key): void
    {
        $this->assertSame(
            ['meta' => ['inner' => [$key => '[REDACTED]', 'note' => 'ok']]],
            $this->redactor->redact(['meta' => ['inner' => [$key => ['a' => 1], 'note' => 'ok']]], ['meta'])
        );
    }

    public function testEmailKeyIsPartiallyMasked(): void
    {
        $this->assertSame(
            ['email' => 'k***@example.com', 'contact_email' => '***'],
            $this->redactor->redact(['email' => 'khang@example.com', 'contact_email' => 'no-at-sign'], ['email', 'contact_email'])
        );
    }

    public function testEmailInsideFreeTextIsMasked(): void
    {
        $this->assertSame(
            ['notes' => 'liên hệ k***@example.com hoặc a***@b.vn'],
            $this->redactor->redact(['notes' => 'liên hệ khang@example.com hoặc an@b.vn'], ['notes'])
        );
    }

    public function testPhoneKeyKeepsLastThreeDigits(): void
    {
        $this->assertSame(
            ['phone' => '***789'],
            $this->redactor->redact(['phone' => '+84 901-234-789'], ['phone'])
        );
    }

    public function testLongStringIsTruncatedTo500Chars(): void
    {
        $result = $this->redactor->redact(['title' => str_repeat('ă', 600)], ['title']);

        $this->assertSame(str_repeat('ă', 500) . '…', $result['title']);
    }

    public function testScalarsAndListsPassThrough(): void
    {
        $data = ['seat_ids' => [3, 1, 2], 'total_vnd' => 150000, 'is_active' => true, 'ratio' => 0.5, 'gone' => null];

        $this->assertSame($data, $this->redactor->redact($data, array_keys($data)));
    }

    public function testInputArrayIsNotModified(): void
    {
        $data = ['password' => 'p', 'email' => 'khang@example.com', 'drop' => 1];
        $copy = $data;

        $this->redactor->redact($data, ['password', 'email']);

        $this->assertSame($copy, $data);
    }

    /**
     * @return iterable<string, array{array<string,mixed>}>
     */
    public static function unsafeValues(): iterable
    {
        yield 'object' => [['meta' => new stdClass()]];
        yield 'infinite float' => [['meta' => INF]];
        yield 'nan' => [['meta' => NAN]];
        yield 'depth 5' => [['meta' => ['b' => ['c' => ['d' => ['e' => 1]]]]]];
    }

    #[DataProvider('unsafeValues')]
    public function testUnsafeValuesAreRejected(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->redactor->redact($data, ['meta']);
    }

    public function testDepthFourIsAllowed(): void
    {
        $data = ['meta' => ['b' => ['c' => ['d' => 1]]]];

        $this->assertSame($data, $this->redactor->redact($data, ['meta']));
    }
}
