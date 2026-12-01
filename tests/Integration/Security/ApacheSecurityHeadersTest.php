<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security;

use PHPUnit\Framework\TestCase;

/**
 * Header bảo mật qua Apache thật của verify stack: file tĩnh không đi qua Laravel vẫn có `nosniff`
 * (`public/.htaccess`), response PHP không bị lặp header. Chỉ gọi route không ghi phiên.
 */
final class ApacheSecurityHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('CINEMA_VERIFY_STACK') !== '1') {
            $this->markTestSkipped('Chỉ chạy trong verify stack (cần Apache).');
        }
    }

    public function testStaticAssetCarriesNosniffOnce(): void
    {
        $headers = $this->headers('/assets/css/app.css');

        $this->assertSame(['nosniff'], $headers['x-content-type-options'] ?? []);
    }

    public function testPhpResponseCarriesEachHeaderExactlyOnce(): void
    {
        $headers = $this->headers('/health');

        $this->assertSame(['nosniff'], $headers['x-content-type-options'] ?? []);
        $this->assertSame(['DENY'], $headers['x-frame-options'] ?? []);
        $this->assertSame(['strict-origin-when-cross-origin'], $headers['referrer-policy'] ?? []);
        $this->assertCount(1, $headers['content-security-policy'] ?? []);
        $this->assertStringContainsString("frame-ancestors 'none'", $headers['content-security-policy'][0]);
        $this->assertArrayNotHasKey('set-cookie', $headers);
    }

    /** @return array<string, list<string>> tên header viết thường */
    private function headers(string $path): array
    {
        $ch = curl_init('http://127.0.0.1' . $path);
        $this->assertNotFalse($ch);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
        $response = curl_exec($ch);
        $this->assertIsString($response, 'curl lỗi: ' . curl_error($ch));
        $this->assertSame(200, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE));

        $headers = [];
        $block = substr($response, 0, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE));
        foreach (preg_split('/\R/', $block) ?: [] as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))][] = trim($value);
            }
        }

        return $headers;
    }
}
