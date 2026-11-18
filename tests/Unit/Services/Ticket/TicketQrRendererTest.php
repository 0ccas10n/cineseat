<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services\Ticket;

use App\Services\Crypto\TokenVault;
use App\Services\Ticket\TicketQrRenderer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** @group unit */
final class TicketQrRendererTest extends TestCase
{
    private const PREFIX = 'data:image/svg+xml;base64,';

    public function testReturnsSvgDataUri(): void
    {
        $uri = (new TicketQrRenderer())->dataUri($this->token());

        $this->assertStringStartsWith(self::PREFIX, $uri);
        $svg = base64_decode(substr($uri, strlen(self::PREFIX)), true);
        $this->assertIsString($svg);
        $this->assertMatchesRegularExpression('/\A(?:<\?xml|<svg)/', $svg);
        $this->assertStringContainsString('</svg>', $svg);
        $xml = simplexml_load_string($svg, options: LIBXML_NONET);
        $this->assertNotFalse($xml);
        $this->assertSame('svg', $xml->getName());
    }

    public function testDeterministicPerTokenAndDistinctAcrossTokens(): void
    {
        $renderer = new TicketQrRenderer();
        $token = $this->token();
        $uri = $renderer->dataUri($token);

        $this->assertSame($uri, $renderer->dataUri($token));
        $this->assertNotSame($uri, $renderer->dataUri($this->token()));
    }

    public function testSvgDoesNotContainTokenTextInCommonEncodings(): void
    {
        $token = $this->token();
        $uri = (new TicketQrRenderer())->dataUri($token);
        $svg = base64_decode(substr($uri, strlen(self::PREFIX)), true);
        $base64 = base64_encode($token);

        $this->assertIsString($svg);
        foreach ([
            'raw' => $token,
            'base64' => $base64,
            'base64 without padding' => rtrim($base64, '='),
            'URL' => rawurlencode($token),
            'hex' => bin2hex($token),
        ] as $encoding => $text) {
            $this->assertFalse(str_contains($svg, $text), "SVG chứa token ở dạng $encoding.");
        }
    }

    public function testRejectsEmptyToken(): void
    {
        $renderer = new TicketQrRenderer();

        $this->expectException(InvalidArgumentException::class);
        $renderer->dataUri('');
    }

    private function token(): string
    {
        $vault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        return $vault->newToken()['raw'];
    }
}
