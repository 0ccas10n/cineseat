<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Services\AuthService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Hiển thị form và xử lý đăng nhập trên nhóm web.
 *
 * redirect()->away() giữ Location tương đối như router cũ, không ghép APP_URL.
 */
final class LoginController
{
    public function show(): View|RedirectResponse
    {
        return Auth::check() ? redirect()->away('/') : view('auth.login');
    }

    public function store(LoginRequest $request, AuthService $auth): RedirectResponse
    {
        $input = $request->validated();
        $auth->login($input['email'], $input['password']);

        return redirect()->away('/');
    }
}
