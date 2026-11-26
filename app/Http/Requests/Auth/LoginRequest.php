<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\AuthService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

final class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Auth::guest();
    }

    public function rules(): array
    {
        return [
            'email' => ['present', 'string'],
            'password' => ['present', 'string'],
        ];
    }

    public function validationData(): array
    {
        // Giữ cách đọc giá trị vô hướng từ form cũ.
        $email = $this->post('email');
        $password = $this->post('password');

        return [
            'email' => is_scalar($email) ? (string) $email : '',
            'password' => is_scalar($password) ? (string) $password : '',
        ];
    }

    protected function failedAuthorization(): void
    {
        throw new AlreadyAuthenticatedException();
    }

    protected function passedValidation(): void
    {
        $input = $this->validated();
        AuthService::validateLogin($input['email'], $input['password']);
    }
}
