<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Response — hợp đồng phản hồi HTTP trong dự án.
 *
 * Mục đích:
 * - Cho Router hook (trước dispatch) một cơ chế chuẩn để dừng dispatch
 *   và trả về phản hồi ngay. Trước Response, hook chỉ có thể ghi đè
 *   `http_response_code()` + `header()` + `echo`, khó test và dễ quên.
 * - Cho handler route một cách đóng gói kết quả (status + headers + body)
 *   thay vì trả về mảng rời rạc.
 *
 * Không phải HTTP message đầy đủ (RFC 7230) — chỉ là cấu trúc tối thiểu
 * đủ cho giai đoạn 2 (Router hook, /health 200/503, trang lỗi).
 *
 * Phân biệt với handler closure: closure trả Response; Router/FrontController
 * đọc Response và ghi ra SAPI (Apache, CLI test, ...).
 */
final class Response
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
