<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Request — đóng gói thông tin HTTP request hiện tại.
 *
 * Production đọc từ $_SERVER + $_GET + $_POST.
 * Test dùng Request::forTest() để không phụ thuộc global state.
 */
final class Request
{
    private string $method;
    private string $path;
    private array $queryParams;
    private array $postParams;
    private array $serverParams;

    public function __construct(
        string $method,
        string $path,
        array $queryParams = [],
        array $postParams = [],
        array $serverParams = []
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->queryParams = $queryParams;
        $this->postParams = $postParams;
        $this->serverParams = $serverParams;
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
            $_SERVER
        );
    }

    /**
     * Tạo Request cho test, không đụng $_SERVER.
     */
    public static function forTest(string $method, string $path, array $query = []): self
    {
        return new self($method, $path, $query);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQueryParams(): array
    {
        return $this->queryParams;
    }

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
}