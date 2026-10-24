<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use App\Services\Auth\ForbiddenException;
use App\Services\Auth\ServiceUnavailableException;
use PDOException;

/**
 * Bảo vệ API quản trị: load session → refresh → user → quyền admin → CSRF.
 * Không tạo guest session hoặc lookup lại session qua AuthService.
 * Mọi phản hồi chặn đều là JSON, không chứa chi tiết storage hay token.
 */
final class RoleMiddleware
{
    /** Method phải có CSRF token. GET/HEAD chỉ cần đăng nhập + quyền. */
    private const CSRF_REQUIRED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(private readonly AppContext $context)
    {
    }

    public function handle(Request $request): ?Response
    {
        try {
            // Session không còn hợp lệ sau refresh phải bị loại bỏ.
            $session = $this->context->loadSession($request);
            if ($session !== null && !$this->context->refreshSession()) {
                $session = null;
            }

            if ($session === null || $session['user_id'] === null) {
                return $this->jsonError(401, 'unauthenticated');
            }

            // Giữ kiểm tra user tồn tại và trạng thái active của luồng auth.
            $userId = (int) $session['user_id'];
            $user = (new User($this->context->database()))->findById($userId);
            if ($user === null || ($user['status'] ?? '') !== 'active') {
                return $this->jsonError(401, 'unauthenticated');
            }

            // Resolve mã admin, không phụ thuộc id hay cho phép role khác thay thế.
            $this->context->auth->requireRoleByCode($userId, 'admin');

            if (in_array($request->getMethod(), self::CSRF_REQUIRED_METHODS, true)) {
                $csrf = $this->context->csrf;
                // getInput() fallback query URL; chỉ nhận POST body hoặc header.
                $token = $request->getPost($csrf->fieldName())
                    ?? $request->getHeader($csrf->headerName());
                if (!$csrf->validateToken(
                    (int) $session['id'],
                    is_string($token) ? $token : null
                )) {
                    return $this->jsonError(403, 'invalid_csrf');
                }
            }
        } catch (ForbiddenException) {
            return $this->jsonError(403, 'forbidden');
        } catch (PDOException | ServiceUnavailableException) {
            // Bao cả storage session, refresh, user, role và CSRF bằng JSON 503.
            return $this->jsonError(503, 'service_unavailable');
        }

        return null;
    }

    /** Phản hồi lỗi thống nhất, chỉ công khai mã lỗi cố định. */
    private function jsonError(int $status, string $code): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode(['ok' => false, 'error' => $code], JSON_THROW_ON_ERROR)
        );
    }
}
