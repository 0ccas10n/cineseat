<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\GoogleEmailTakenException;
use App\Services\Auth\GoogleOAuthClient;
use App\Services\Auth\GoogleOAuthException;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\ValidationException;
use App\Services\AuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Đăng nhập bằng Google (Q21): `redirect` gửi khách sang Google kèm `state` + PKCE, `callback` nhận `code` rồi đăng
 * nhập qua AuthService. Mọi lỗi đưa về `/login` kèm thông báo một lần (`google_error`), không hiện trang lỗi.
 * Chưa cấu hình client ID/secret thì cả hai trả 404.
 */
final class GoogleLoginController
{
    public const SESSION_KEY = 'google_oauth';
    public const FLASH_ERROR = 'google_error';
    public const FLASH_EMAIL = 'google_email';

    public function redirect(Request $request, GoogleOAuthClient $google): RedirectResponse
    {
        abort_unless($google->isConfigured(), 404);
        if (Auth::check()) {
            return redirect()->away('/');
        }

        $state = self::randomToken();
        $verifier = self::randomToken();
        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'verifier' => $verifier,
            'return_to' => LoginController::safeReturnPath($request->query('return_to')),
        ]);

        return redirect()->away($google->authorizationUrl($state, $verifier));
    }

    public function callback(Request $request, GoogleOAuthClient $google, AuthService $auth): RedirectResponse
    {
        abort_unless($google->isConfigured(), 404);
        // Lấy rồi xóa ngay: `state` chỉ dùng một lần, kể cả khi lần này thất bại.
        $pending = $request->session()->pull(self::SESSION_KEY);

        if ($request->query('error') !== null) {
            return self::backToLogin('Bạn đã hủy đăng nhập bằng Google.');
        }
        $state = $request->query('state');
        $code = $request->query('code');
        if (
            !is_array($pending) || !is_string($pending['state'] ?? null) || !is_string($pending['verifier'] ?? null)
            || !is_string($state) || !hash_equals($pending['state'], $state) || !is_string($code) || $code === ''
        ) {
            return self::backToLogin('Phiên đăng nhập Google đã hết hạn, hãy thử lại.');
        }

        try {
            $identity = $google->fetchIdentity($code, $pending['verifier']);
            $user = $auth->loginWithGoogle($identity);
        } catch (GoogleOAuthException | ServiceUnavailableException $error) {
            report($error);

            return self::backToLogin('Không kết nối được Google, hãy thử lại.');
        } catch (GoogleEmailTakenException) {
            return self::backToLogin('Email này đã đăng ký bằng mật khẩu. Hãy đăng nhập bằng mật khẩu.')
                ->with(self::FLASH_EMAIL, $identity->email);
        } catch (ValidationException) {
            return self::backToLogin('Email Google chưa được xác minh.');
        } catch (AccountLockedException) {
            return self::backToLogin('Tài khoản đã bị khoá.');
        } catch (AlreadyAuthenticatedException) {
            return redirect()->away('/');
        }

        return redirect()->away(
            (is_string($pending['return_to'] ?? null) ? $pending['return_to'] : null) ?? LoginController::homeFor($user)
        );
    }

    /** Link nút "Đăng nhập với Google"; null khi chưa cấu hình để view ẩn nút. */
    public static function startUrl(GoogleOAuthClient $google, string $returnTo): ?string
    {
        if (!$google->isConfigured()) {
            return null;
        }

        return '/auth/google' . ($returnTo === '' ? '' : '?return_to=' . rawurlencode($returnTo));
    }

    private static function backToLogin(string $message): RedirectResponse
    {
        return redirect()->away('/login')->with(self::FLASH_ERROR, $message);
    }

    /** 32 byte ngẫu nhiên, base64url không padding (43 ký tự). */
    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
