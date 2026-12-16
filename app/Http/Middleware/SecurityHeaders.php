<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header bảo mật cho mọi response của app. Header controller đã đặt được giữ nguyên (trang giữ token đặt
 * `Referrer-Policy` và CSP chặt hơn). Đổi phiên bản Bootstrap hay thêm CDN trong view phải sửa CSP ở đây,
 * nếu không trình duyệt chặn (`ContentSecurityPolicyTest` bắt phần nằm trong Blade, không bắt URL tạo trong JS).
 * File tĩnh không đi qua đây: `nosniff` của chúng đặt ở `public/.htaccess`.
 */
final class SecurityHeaders
{
    private const BOOTSTRAP = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/';
    private const ICONS = 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = [
            'Content-Security-Policy' => self::contentSecurityPolicy(),
            // Bằng mặc định của trình duyệt: query không ra ngoài origin, cổng thanh toán không đổi hành vi.
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
        ];
        foreach ($headers as $name => $value) {
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /** @param bool $localScriptsOnly trang giữ token hoặc mã QR: không chạy script từ xa */
    public static function contentSecurityPolicy(bool $localScriptsOnly = false): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self'" . ($localScriptsOnly ? '' : ' ' . self::BOOTSTRAP),
            "style-src 'self' " . self::BOOTSTRAP . ' ' . self::ICONS . ' https://fonts.googleapis.com',
            // Sơ đồ ghế và vài bảng quản trị dùng thuộc tính style=.
            "style-src-attr 'unsafe-inline'",
            "font-src 'self' https://fonts.gstatic.com " . self::ICONS,
            // Poster nhập tay hoặc từ TMDB là URL https bất kỳ; `data:` cho mã QR và nền SVG của Bootstrap.
            "img-src 'self' data: https:",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);
    }
}
