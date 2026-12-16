<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Auth\GoogleOAuthClient;
use App\Services\AuthService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Hiển thị form và xử lý đăng nhập trên nhóm web.
 *
 * redirect()->away() giữ Location tương đối như router cũ, không ghép APP_URL.
 * Sau đăng nhập: quay lại trang khách đang xem (`return_to`), nếu không có thì về trang chính của vai trò.
 */
final class LoginController
{
    private const NO_RETURN_PATHS = ['/', '/login', '/register', '/logout'];

    public function show(Request $request, GoogleOAuthClient $google): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->away('/');
        }
        $returnTo = self::returnFromReferer($request) ?? '';
        // Lỗi đăng nhập Google được flash khi callback đưa khách về đây.
        $error = $request->session()->get(GoogleLoginController::FLASH_ERROR);
        $email = $request->session()->get(GoogleLoginController::FLASH_EMAIL);

        return view('auth.login', [
            'return_to' => $returnTo,
            'google_url' => GoogleLoginController::startUrl($google, $returnTo),
            'error' => is_string($error) ? __($error) : null,
            'email' => is_string($email) ? $email : '',
        ]);
    }

    public function store(LoginRequest $request, AuthService $auth): RedirectResponse
    {
        $input = $request->validated();
        $user = $auth->login($input['email'], $input['password']);

        return redirect()->away(self::safeReturnPath($request->post('return_to')) ?? self::homeFor($user));
    }

    /** Chỉ nhận đường dẫn nội bộ dạng `/x?y`; chặn `//host`, `/\host`, ký tự điều khiển và trang auth. */
    public static function safeReturnPath(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 2000) {
            return null;
        }
        if (preg_match('#\A/(?![/\\\\])[^\s\\\\\x00-\x1F\x7F]*\z#', $value) !== 1) {
            return null;
        }
        $path = parse_url($value, PHP_URL_PATH);

        return is_string($path) && !in_array($path, self::NO_RETURN_PATHS, true) ? $value : null;
    }

    public static function homeFor(User $user): string
    {
        $gate = Gate::forUser($user);

        return match (true) {
            $gate->allows('bookings.view') => '/admin',
            $gate->allows('checkin.perform') => '/staff/checkin',
            default => '/',
        };
    }

    /** Referer cùng origin (Referrer-Policy strict-origin-when-cross-origin giữ path khi cùng site). */
    private static function returnFromReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer');
        if (!is_string($referer) || $referer === '') {
            return null;
        }
        $parts = parse_url($referer);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (strcasecmp($origin, $request->getSchemeAndHttpHost()) !== 0) {
            return null;
        }

        return self::safeReturnPath(($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''));
    }
}
