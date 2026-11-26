<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Response;
use App\Core\View;
use App\Middleware\RoleMiddleware;

/**
 * Đổi mã lỗi của RoleMiddleware::authorize() sang phản hồi HTML cho vùng `/admin`, `/staff` trên
 * Router cũ (path chưa chuyển, sai method); mã lạ chặn như 503. Mọi phản hồi gửi `no-store`.
 * shortcut: xóa cùng Router cũ ở P11.
 */
final class GuardFailurePage
{
    public function __construct(private readonly View $view)
    {
    }

    public function response(string $code): Response
    {
        return match ($code) {
            RoleMiddleware::UNAUTHENTICATED => Response::redirect('/login')
                ->withHeader('Cache-Control', 'no-store'),
            RoleMiddleware::FORBIDDEN, RoleMiddleware::INVALID_CSRF => $this->html(403, 'main', 'errors/403', [
                'page_title' => '403 — Không có quyền truy cập',
            ]),
            default => $this->html(503, '', 'health/unavailable', ['page_title' => '503 — Service Unavailable']),
        };
    }

    /** @param array<string,mixed> $data */
    private function html(int $status, string $layout, string $template, array $data): Response
    {
        // View dùng chung giữa controller: luôn đặt layout tường minh trước khi render.
        $body = $this->view->setLayout($layout)->render($template, $data);

        return new Response($status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], $body);
    }
}
