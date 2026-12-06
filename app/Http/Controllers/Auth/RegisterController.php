<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\RegisterRequest;
use App\Services\Auth\GoogleOAuthClient;
use App\Services\AuthService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Hiển thị form và tạo tài khoản khách hàng.
 *
 * redirect()->away() giữ Location tương đối như router cũ, không ghép APP_URL.
 */
final class RegisterController
{
    public function show(GoogleOAuthClient $google): View|RedirectResponse
    {
        return Auth::check()
            ? redirect()->away('/')
            : view('auth.register', ['google_url' => GoogleLoginController::startUrl($google, '')]);
    }

    public function store(RegisterRequest $request, AuthService $auth): RedirectResponse
    {
        $input = $request->validated();
        $auth->register($input['email'], $input['password'], $input['full_name'], $input['phone']);

        return redirect()->away('/login');
    }
}
