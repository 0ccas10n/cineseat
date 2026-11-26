<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Services\AuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * Hiển thị xác nhận và thu hồi phiên đăng nhập.
 *
 * redirect()->away() giữ Location tương đối như router cũ, không ghép APP_URL.
 */
final class LogoutController
{
    public function show(): Response|RedirectResponse
    {
        if (Auth::guest()) {
            return redirect()->away('/');
        }

        return response()->view('auth.logout', [], 200, ['Cache-Control' => 'no-store']);
    }

    public function destroy(AuthService $auth): RedirectResponse
    {
        $auth->logout();

        return redirect()->away('/');
    }
}
