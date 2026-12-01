<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\AuthService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

final class RegisterRequest extends FormRequest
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
            'full_name' => ['present', 'string'],
            'phone' => ['present', 'nullable', 'string'],
        ];
    }

    public function validationData(): array
    {
        // Giữ cách đọc giá trị vô hướng từ form cũ.
        $input = [];
        foreach (['email', 'password', 'full_name', 'phone'] as $field) {
            $value = $this->post($field);
            $input[$field] = is_scalar($value) ? (string) $value : '';
        }
        $input['phone'] = $input['phone'] ?: null;

        return $input;
    }

    protected function failedAuthorization(): void
    {
        throw new AlreadyAuthenticatedException();
    }

    protected function passedValidation(): void
    {
        $input = $this->validated();
        AuthService::validateRegistration($input['email'], $input['password'], $input['full_name'], $input['phone']);
    }
}
