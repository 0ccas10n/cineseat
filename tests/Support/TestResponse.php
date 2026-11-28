<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Response đã lọc header tự sinh, để test so status, header và body. */
final class TestResponse
{
    /**
     * @param int                       $status  HTTP status code (200, 404, 405, 503, ...).
     * @param array<string, string>     $headers Map header => value (không bao gồm status).
     * @param string                    $body    Body (string thuần).
     */
    public function __construct(
        private int $status,
        private array $headers = [],
        private string $body = ''
    ) {
    }

    public static function ok(string $body = '', array $headers = []): self
    {
        return new self(200, $headers, $body);
    }

    public static function serviceUnavailable(string $body = '', array $headers = []): self
    {
        return new self(503, $headers, $body);
    }

    public static function notFound(string $body = '', array $headers = []): self
    {
        return new self(404, $headers, $body);
    }

    public static function methodNotAllowed(string $body = '', array $allowed = [], array $headers = []): self
    {
        $headers = ['Allow' => implode(', ', $allowed)] + $headers;
        return new self(405, $headers, $body);
    }

    public static function unauthorized(string $body = '', array $headers = []): self
    {
        return new self(401, $headers, $body);
    }

    public static function forbidden(string $body = '', array $headers = []): self
    {
        return new self(403, $headers, $body);
    }

    public static function tooManyRequests(string $body = '', int $retryAfter = 0, array $headers = []): self
    {
        if ($retryAfter > 0) {
            $headers = ['Retry-After' => (string) $retryAfter] + $headers;
        }
        return new self(429, $headers, $body);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, ['Location' => $location], '');
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function withBody(string $body): self
    {
        $clone = clone $this;
        $clone->body = $body;
        return $clone;
    }
}
