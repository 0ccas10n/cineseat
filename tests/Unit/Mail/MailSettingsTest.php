<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mail;

use App\Services\Mail\MailSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

final class MailSettingsTest extends TestCase
{
    public function testProductionWithoutDsnIsRejected(): void
    {
        $result = $this->configure(['dsn' => null], 'production');
        self::assertInstanceOf(InvalidArgumentException::class, $result);
        self::assertStringNotContainsString('smtp', $result->getMessage());
    }

    public function testDevWithoutDsnDefaultsToMailpit(): void
    {
        $result = $this->configure(['dsn' => null]);
        self::assertFalse($result instanceof Throwable, 'Không dựng được transport Mailpit mặc định.');
        // Chuỗi của transport cho biết máy chủ mặc định mà không mở kết nối.
        self::assertStringContainsString('mailpit:1025', (string) $result);
        $restartThreshold = new ReflectionProperty(SmtpTransport::class, 'restartThreshold');
        self::assertSame(PHP_INT_MAX, $restartThreshold->getValue($result));
    }

    /** @return array<string, array{string}> */
    public static function nonSmtpSchemes(): array
    {
        return [
            'null' => ['null://null'],
            'sendmail' => ['sendmail://default'],
            'native' => ['native://default'],
        ];
    }

    #[DataProvider('nonSmtpSchemes')]
    public function testRejectsNonSmtpSchemes(string $dsn): void
    {
        self::assertInstanceOf(InvalidArgumentException::class, $this->configure(['dsn' => $dsn]));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidFromAndTimeout(): array
    {
        return [
            'địa chỉ gửi sai' => [['from_email' => 'wrong']],
            'timeout thấp' => [['timeout_seconds' => 0]],
            'timeout cao' => [['timeout_seconds' => 61]],
        ];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidFromAndTimeout')]
    public function testRejectsInvalidFromAndTimeout(array $overrides): void
    {
        self::assertInstanceOf(InvalidArgumentException::class, $this->configure($overrides));
    }

    public function testDsnNeverAppearsInErrorMessage(): void
    {
        $result = $this->configure(['dsn' => 'native://user:secret@example.com'], 'production');
        self::assertInstanceOf(InvalidArgumentException::class, $result);
        self::assertFalse(str_contains($result->getMessage(), 'secret'), 'Lỗi cấu hình làm lộ DSN.');
    }

    public function testInvalidSmtpDsnHasSanitizedErrorMessage(): void
    {
        $secret = 'secret-' . bin2hex(random_bytes(12));
        $result = $this->configure(['dsn' => 'smtp://user:' . $secret . '@example.com:bad-port'], 'production');

        self::assertInstanceOf(InvalidArgumentException::class, $result);
        self::assertFalse(str_contains($result->getMessage(), $secret), 'Lỗi transport làm lộ DSN.');
        self::assertSame('Cấu hình transport mail không hợp lệ.', $result->getMessage());
    }

    /** @param array<string, mixed> $overrides */
    private function configure(array $overrides, string $environment = 'development'): TransportInterface|Throwable
    {
        $config = $overrides + [
            'dsn' => 'smtp://mailpit:1025',
            'from_email' => 'cinema@example.com',
            'timeout_seconds' => 30,
        ];

        try {
            return MailSettings::transport($config, $environment);
        } catch (Throwable $error) {
            return $error;
        }
    }
}
