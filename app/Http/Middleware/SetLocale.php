<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chọn ngôn ngữ giao diện (vi mặc định, en) theo cookie `cb_locale` do `locale.js` đặt. Chạy toàn cục nên trang lỗi
 * và route ngoài nhóm `web` cũng theo ngôn ngữ đã chọn. Cookie không mã hóa (đã loại khỏi EncryptCookies) vì
 * JavaScript ghi nó; giá trị lạ bị bỏ qua.
 */
final class SetLocale
{
    public const COOKIE = 'cb_locale';
    public const SUPPORTED = ['vi', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->cookies->get(self::COOKIE);
        app()->setLocale(in_array($locale, self::SUPPORTED, true) ? $locale : 'vi');

        return $next($request);
    }
}
