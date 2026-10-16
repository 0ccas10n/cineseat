<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * View — render template với layout dùng chung + escape HTML.
 *
 * Quy tắc:
 * - Template nằm trong app/Views/, ví dụ "home/index" => app/Views/home/index.php.
 * - Layout nằm trong app/Views/layouts/, ví dụ "main" => app/Views/layouts/main.php.
 * - Layout nhận biến $content (output của view con) và các biến từ assign().
 * - View gọi $this->escape($value) để escape HTML (helper e() cũng có).
 *
 * CHƯA render gì khi controller gọi render(): chỉ trả chuỗi. Controller
 * tự quyết định echo hay ghi vào response. Điều này giúp test không phụ
 * thuộc global output buffer.
 */
final class View
{
    private string $layout = 'main';
    /** @var array<string, mixed> */
    private array $data = [];

    public function setLayout(string $layout): self
    {
        $this->layout = $layout;
        return $this;
    }

    public function assign(string $key, mixed $value): self
    {
        $this->data[$key] = $value;
        return $this;
    }

    /**
     * Render template, bọc trong layout nếu layout trống/None thì trả thẳng.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = []): string
    {
        $merged = array_merge($this->data, $data);
        $viewFile = $this->resolveView($template);
        if (!is_file($viewFile)) {
            throw new RuntimeException("View template not found: {$template} ({$viewFile})");
        }

        $content = $this->renderFile($viewFile, $merged);

        if ($this->layout === '') {
            return $content;
        }

        $layoutFile = $this->resolveLayout($this->layout);
        if (!is_file($layoutFile)) {
            throw new RuntimeException("View layout not found: {$this->layout} ({$layoutFile})");
        }

        return $this->renderFile($layoutFile, $merged + ['content' => $content]);
    }

    public function escape(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public function e(mixed $value): string
    {
        return $this->escape($value);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFile(string $file, array $data): string
    {
        // Bind $this của View vào scope để view gọi $this->escape(...).
        // Truyền $data như các biến cục bộ.
        $__view = $this;
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $file;
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    private function resolveView(string $template): string
    {
        return $this->viewsDir() . '/' . str_replace('.', '/', $template) . '.php';
    }

    private function resolveLayout(string $layout): string
    {
        return $this->viewsDir() . '/layouts/' . $layout . '.php';
    }

    private function viewsDir(): string
    {
        return dirname(__DIR__) . '/Views';
    }
}