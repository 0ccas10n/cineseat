<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Request — đóng gói thông tin HTTP request hiện tại.
 *
 * Production đọc từ $_SERVER + $_GET + $_POST + $_COOKIE.
 * Test dùng Request::forTest() để không phụ thuộc global state.
 */
final class Request
{
    private string $method;
    private string $path;
    /** @var array<string, mixed> */
    private array $queryParams;
    /** @var array<string, mixed> */
    private array $postParams;
    /** @var array<string, mixed> */
    private array $serverParams;
    /** @var array<string, mixed> */
    private array $cookies;
    /** @var array<string, mixed> */
    private array $attributes;

    /**
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $postParams
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $attributes Middleware-set attributes (immutable on this instance)
     */
    public function __construct(
        string $method,
        string $path,
        array $queryParams = [],
        array $postParams = [],
        array $serverParams = [],
        array $cookies = [],
        array $attributes = []
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->queryParams = $queryParams;
        $this->postParams = $postParams;
        $this->serverParams = $serverParams;
        $this->cookies = $cookies;
        $this->attributes = $attributes;
    }

    /**
     * Khởi tạo Request từ biến superglobal. Dùng ở front controller.
     */
    public static function capture(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $pos = strpos($uri, '?');
        $path = $pos === false ? $uri : substr($uri, 0, $pos);
        return new self(
            $method,
            $path,
            $_GET,
            $_POST,
            $_SERVER,
            $_COOKIE,
            []
        );
    }

    /**
     * Tạo Request cho test, không đụng $_SERVER.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @param array<string, mixed> $cookies
     */
    public static function forTest(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $server = [],
        array $cookies = []
    ): self {
        return new self($method, $path, $query, $post, $server, $cookies, []);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /** @return array<string, mixed> */
    public function getQueryParams(): array
    {
        return $this->queryParams;
    }

    /** @return array<string, mixed> */
    public function getPostParams(): array
    {
        return $this->postParams;
    }

    public function getQuery(string $key, mixed $default = null): mixed
    {
        return $this->queryParams[$key] ?? $default;
    }

    public function getPost(string $key, mixed $default = null): mixed
    {
        return $this->postParams[$key] ?? $default;
    }

    public function getHeader(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->serverParams[$key] ?? null;
        return $value === null ? null : (string) $value;
    }

    // ----- Batch A: Request extensions -----

    /**
     * Đọc giá trị cookie.
     */
    public function getCookie(string $name): ?string
    {
        $value = $this->cookies[$name] ?? null;
        return $value === null ? null : (string) $value;
    }

    /**
     * Đọc input: POST trước, fallback query string.
     * KHÔNG đọc JSON body.
     */
    public function getInput(string $key, mixed $default = null): mixed
    {
        if (isset($this->postParams[$key])) {
            return $this->postParams[$key];
        }
        return $this->queryParams[$key] ?? $default;
    }

    /**
     * Đọc raw body (php://input). Cache trong attribute để gọi nhiều lần.
     */
    public function getRawBody(): ?string
    {
        if (isset($this->attributes['__rawBody'])) {
            return $this->attributes['__rawBody'];
        }
        $body = file_get_contents('php://input');
        return $body === '' ? null : $body;
    }

    /**
     * Đọc IP client từ REMOTE_ADDR.
     * KHÔNG dùng X-Forwarded-For (chưa có reverse proxy chuẩn hoá).
     */
    public function getClientIp(): ?string
    {
        $ip = $this->serverParams['REMOTE_ADDR'] ?? null;
        return $ip === null ? null : (string) $ip;
    }

    /**
     * Gắn attribute (immutable — trả instance mới).
     */
    public function withAttribute(string $key, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes = $this->attributes;
        $clone->attributes[$key] = $value;
        return $clone;
    }

    /**
     * Đọc attribute đã gắn bởi middleware.
     */
    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }
}
