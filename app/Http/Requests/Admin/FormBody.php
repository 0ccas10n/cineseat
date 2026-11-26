<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Http\Request;

/** Body của route quản trị giữ ngữ nghĩa `$_POST`: chỉ POST dạng form, body JSON bị bỏ qua. */
final class FormBody
{
    /** @return array<array-key,mixed> */
    public static function of(Request $request): array
    {
        $type = strtolower((string) $request->server('CONTENT_TYPE', ''));
        $isForm = str_starts_with($type, 'application/x-www-form-urlencoded')
            || str_starts_with($type, 'multipart/form-data');

        return $request->getRealMethod() === 'POST' && $isForm ? $request->request->all() : [];
    }
}
