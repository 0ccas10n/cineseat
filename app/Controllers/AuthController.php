<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\AuthException;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ValidationException;

/**
 * AuthController — xử lý form và submit cho /login, /register, /logout.
 *
 * Quy tắc:
 * - KHÔNG validate lại input: `AuthService` đã validate. Controller chỉ đọc
 *   input và gọi service.
 * - Trang xác nhận đăng xuất yêu cầu session đã đăng nhập.
 * - Redirect cố định (`/`, `/login`). KHÔNG lưu return target → không có
 *   cơ chế open redirect.
 * - KHÔNG render lại password. KHÔNG log password / token / secret.
 * - Status lấy thẳng từ `$e->statusCode()` (hợp đồng Batch B) — không
 *   bảng mapping riêng.
 * - Session đã load + refresh trong `before` hook; controller chỉ đọc
 *   `currentSessionRow()`, không lookup lần 2.
 */
final class AuthController
{
    public function __construct(
        private readonly AppContext $context,
        private readonly View $view
    ) {
    }

    // -----------------------------------------------------------------
    // GET /login
    // -----------------------------------------------------------------

    public function loginForm(Request $request): Response
    {
        if ($this->isAuthenticated()) {
            return Response::redirect('/');
        }
        return $this->renderForm($request, 'auth/login', 'Đăng nhập', null, ['email' => '']);
    }

    // -----------------------------------------------------------------
    // POST /login
    // -----------------------------------------------------------------

    public function loginSubmit(Request $request): Response
    {
        // Guard HTTP: đã auth → 409 trước khi kiểm credentials.
        // Dùng row đã resolve trong AppContext (loadSession), không query lại.
        if ($this->isAuthenticated()) {
            try {
                throw new AlreadyAuthenticatedException();
            } catch (AuthException $e) {
                return $this->renderForm($request, 'auth/login', 'Đăng nhập', $e, [
                    'email' => $this->postString($request, 'email'),
                ]);
            }
        }

        $email = $this->postString($request, 'email');

        try {
            $result = $this->context->auth->login(
                $request,
                $email,
                $this->postString($request, 'password')
            );
        } catch (AuthException $e) {
            return $this->renderForm($request, 'auth/login', 'Đăng nhập', $e, ['email' => $email]);
        }

        // Session đã đổi ở service (rotate giữ id, hoặc create). Phát secret mới.
        $this->context->emitSessionCookie($result['secret']);
        return Response::redirect('/');
    }

    // -----------------------------------------------------------------
    // GET /register
    // -----------------------------------------------------------------

    public function registerForm(Request $request): Response
    {
        if ($this->isAuthenticated()) {
            return Response::redirect('/');
        }
        return $this->renderForm($request, 'auth/register', 'Đăng ký', null, [
            'full_name' => '',
            'email' => '',
            'phone' => '',
        ]);
    }

    // -----------------------------------------------------------------
    // POST /register
    // -----------------------------------------------------------------

    public function registerSubmit(Request $request): Response
    {
        // A1(a): đã đăng nhập → 409, không tạo user, không đổi phiên.
        // `AuthService::register()` không tự kiểm tra session nên phải chặn ở đây.
        $keep = [
            'full_name' => $this->postString($request, 'full_name'),
            'email' => $this->postString($request, 'email'),
            'phone' => $this->postString($request, 'phone'),
        ];

        try {
            if ($this->isAuthenticated()) {
                throw new AlreadyAuthenticatedException();
            }

            $this->context->auth->register(
                $keep['email'],
                $this->postString($request, 'password'),
                $keep['full_name'],
                $keep['phone'] ?: null
            );
        } catch (AuthException $e) {
            return $this->renderForm($request, 'auth/register', 'Đăng ký', $e, $keep);
        }

        // KHÔNG auto-login (đã chốt wave5b) → không đổi session, không set cookie.
        return Response::redirect('/login');
    }

    // -----------------------------------------------------------------
    // GET /logout
    // -----------------------------------------------------------------

    public function logoutForm(Request $request): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::redirect('/');
        }
        return $this->renderForm($request, 'auth/logout', 'Đăng xuất', null, [])
            ->withHeader('Cache-Control', 'no-store');
    }

    // -----------------------------------------------------------------
    // POST /logout
    // -----------------------------------------------------------------

    public function logoutSubmit(Request $request): Response
    {
        try {
            $this->context->auth->logout($request);
        } catch (AuthException $e) {
            // Revoke lỗi → KHÔNG clear cookie. User còn dùng phiên cũ được,
            // không khóa họ ra khỏi hệ thống bằng một lỗi storage tạm thời.
            return $this->errorResponse($e);
        }

        // Revoke thành công → clear cookie. Ghi sau mọi COOKIE_SET nên thắng.
        $this->context->emitClearedSessionCookie();
        return Response::redirect('/');
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * Session hiện tại đã gắn vào user chưa. Chỉ đọc row đã resolve trong
     * `before` hook — không lookup lần 2.
     */
    private function isAuthenticated(): bool
    {
        $row = $this->context->currentSessionRow();
        return $row !== null && $row['user_id'] !== null;
    }

    /**
     * Render form. Tạo guest khi chưa có session hợp lệ (chỉ GET form mới tới
     * đây — POST thiếu session đã bị hook chặn 403 trước).
     *
     * @param array<string,string> $keep dữ liệu điền lại (KHÔNG có password)
     */
    private function renderForm(
        Request $request,
        string $view,
        string $title,
        ?AuthException $error,
        array $keep
    ): Response {
        $row = $this->context->currentSessionRow();
        if ($row === null) {
            $row = $this->context->createGuestSession($request);
        }

        $html = $this->view->setLayout('main')->render($view, [
            'page_title' => $title . ' — Cinema Booking',
            'csrf_field' => $this->context->csrf->fieldName(),
            'csrf_token' => $this->context->csrf->getOrCreateToken((int) $row['id']),
            'error' => $error === null ? null : $this->clientMessage($error),
            'full_name' => $keep['full_name'] ?? '',
            'email' => $keep['email'] ?? '',
            'phone' => $keep['phone'] ?? '',
        ]);

        if ($error !== null) {
            return new Response($error->statusCode(), [], $html);
        }
        return Response::ok($html);
    }

    /**
     * Lỗi không render form (logout, đã đăng nhập khi register). Body tối
     * thiểu, không lộ chi tiết nội bộ.
     */
    private function errorResponse(AuthException $e): Response
    {
        if ($e->statusCode() === 503) {
            return Response::serviceUnavailable($this->safeUnavailableBody());
        }
        return new Response($e->statusCode(), [], $this->clientMessage($e));
    }

    private function safeUnavailableBody(): string
    {
        $this->view->setLayout('');
        return $this->view->render('health/unavailable', [
            'page_title' => '503 — Service Unavailable',
        ]);
    }

    /**
     * Thông báo cho client. KHÔNG lộ chi tiết nội bộ; KHÔNG phân biệt
     * "email không tồn tại" với "sai password" (`AuthService` đã đốt thời
     * gian chống timing leak).
     */
    private function clientMessage(AuthException $e): string
    {
        return match (true) {
            $e instanceof ValidationException => $e->getMessage(),
            $e instanceof EmailTakenException => 'Email đã được sử dụng.',
            $e instanceof InvalidCredentialsException => 'Email hoặc mật khẩu không đúng.',
            $e instanceof AccountLockedException => 'Tài khoản đã bị khoá.',
            $e instanceof AlreadyAuthenticatedException => 'Bạn đã đăng nhập.',
            default => 'Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.',
        };
    }

    private function postString(Request $request, string $key): string
    {
        $value = $request->getPost($key);
        return is_scalar($value) ? (string) $value : '';
    }
}
