<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chọn ngôn ngữ giao diện (vi mặc định, en) theo cookie `cb_locale` do `locale.js` đặt. Chạy toàn cục nên trang lỗi
 * và route ngoài nhóm `web` cũng theo ngôn ngữ đã chọn. Cookie không mã hóa (đã loại khỏi EncryptCookies) vì
 * JavaScript ghi nó; giá trị lạ bị bỏ qua. Query `?lang=` thắng cookie cho riêng request đó (không ghi cookie), để
 * gửi link tiếng Anh cho người không có cookie, như người duyệt Google OAuth.
 */
final class SetLocale
{
    public const COOKIE = 'cb_locale';
    public const QUERY = 'lang';
    public const SUPPORTED = ['vi', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $query = $request->query(self::QUERY);
        $locale = in_array($query, self::SUPPORTED, true) ? $query : $request->cookies->get(self::COOKIE);
        app()->setLocale(in_array($locale, self::SUPPORTED, true) ? $locale : 'vi');

        return $next($request);
    }

    /** Gắn lại `?lang=` hợp lệ của request hiện tại vào path nội bộ; không có thì trả path nguyên vẹn. */
    public static function keepQuery(string $path): string
    {
        $query = request()->query(self::QUERY);

        return in_array($query, self::SUPPORTED, true) ? $path . '?' . self::QUERY . '=' . $query : $path;
    }
}
