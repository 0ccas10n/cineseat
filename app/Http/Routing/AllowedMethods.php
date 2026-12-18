<?php

declare(strict_types=1);

namespace App\Http\Routing;

use App\Services\Payment\PaymentGatewayRegistry;

/**
 * Path thô → method khai báo, để request sai method nhận 405 kèm `Allow`. Mỗi path liệt kê đủ method, GET trước
 * POST. Route đăng nhập (`/login`, `/register`, `/logout`) cố ý vắng mặt: sai method ở đó là 404.
 * Khi thêm route phải thêm vào đây (test so bảng này với router).
 */
final class AllowedMethods
{
    private const ROUTES = [
        '/health' => ['GET'],
        '/' => ['GET'],
        '/about' => ['GET'],
        '/privacy' => ['GET'],
        '/movies' => ['GET'],
        '/showtimes/seats' => ['GET'],
        '/checkout' => ['GET'],
        '/auth/google' => ['GET'],
        '/auth/google/callback' => ['GET'],
        '/api/showtime-seats' => ['GET'],
        '/api/concessions' => ['GET'],
        '/admin/movies' => ['GET'],
        '/admin/movies/import' => ['GET'],
        '/admin/payments' => ['GET'],
        '/api/admin/payments' => ['GET'],
        '/api/admin/payments/detail' => ['GET'],
        '/api/admin/payments/requeue' => ['POST'],
        '/api/admin/payments/dismiss' => ['POST'],
        '/api/admin/payments/record-capture' => ['POST'],
        '/api/admin/payment-reviews/investigate' => ['POST'],
        '/api/admin/payment-reviews/resolve' => ['POST'],
        '/api/admin/refunds/request' => ['POST'],
        '/api/admin/refunds/approve' => ['POST'],
        '/api/admin/refunds/cancel' => ['POST'],
        '/api/admin/refunds/mark-processing' => ['POST'],
        '/api/admin/refunds/record-result' => ['POST'],
        '/api/admin/refunds/record-external' => ['POST'],
        '/admin' => ['GET'],
        '/api/admin/dashboard' => ['GET'],
        '/admin/bookings' => ['GET'],
        '/api/admin/bookings' => ['GET'],
        '/api/admin/bookings/detail' => ['GET'],
        '/api/admin/bookings/resend-mail' => ['POST'],
        '/admin/price-rules' => ['GET'],
        '/api/admin/price-rules' => ['GET', 'POST'],
        '/api/admin/price-rules/deactivate' => ['POST'],
        '/admin/concessions' => ['GET'],
        '/api/admin/concessions' => ['GET', 'POST'],
        '/api/admin/concessions/update' => ['POST'],
        '/admin/audit-logs' => ['GET'],
        '/api/admin/audit-logs' => ['GET'],
        '/admin/failed-mails' => ['GET'],
        '/api/admin/failed-mails' => ['GET'],
        '/api/admin/failed-mails/retry' => ['POST'],
        '/api/admin/movies' => ['GET', 'POST'],
        '/api/admin/movies/detail' => ['GET'],
        '/api/admin/movies/update' => ['POST'],
        '/api/admin/movies/archive' => ['POST'],
        '/api/admin/movies/restore' => ['POST'],
        '/api/admin/tmdb/search' => ['GET'],
        '/api/admin/tmdb/preview' => ['GET'],
        '/api/admin/tmdb/imported' => ['GET'],
        '/api/admin/tmdb/import' => ['POST'],
        '/admin/rooms' => ['GET'],
        '/api/admin/rooms' => ['GET', 'POST'],
        '/api/admin/rooms/detail' => ['GET'],
        '/api/admin/rooms/seats' => ['GET'],
        '/api/admin/rooms/update' => ['POST'],
        '/api/admin/rooms/seats/update' => ['POST'],
        '/admin/showtimes' => ['GET'],
        '/admin/showtimes/detail' => ['GET'],
        '/admin/showtimes/create' => ['GET'],
        '/api/admin/showtimes' => ['GET', 'POST'],
        '/api/admin/showtimes/detail' => ['GET'],
        '/api/admin/showtimes/day' => ['GET'],
        '/api/admin/showtimes/publish' => ['POST'],
        '/api/admin/showtimes/update' => ['POST'],
        '/api/admin/showtimes/cancel' => ['POST'],
        '/api/holds/current' => ['GET'],
        '/api/holds' => ['POST'],
        '/api/holds/replace' => ['POST'],
        '/api/holds/release' => ['POST'],
        '/api/bookings/current' => ['GET'],
        '/api/bookings' => ['POST'],
        '/api/bookings/cancel' => ['POST'],
        '/api/bookings/pay' => ['POST'],
        '/api/bookings/payment-status' => ['GET'],
        '/payments/return' => ['GET'],
        '/account/bookings' => ['GET'],
        '/account/bookings/show' => ['GET'],
        '/bookings/view' => ['GET'],
        '/api/bookings/view' => ['POST'],
        '/staff/checkin' => ['GET'],
        '/api/staff/checkins' => ['POST'],
    ];

    /** Chỉ có khi cổng giả lập được bật ngoài production. */
    private const FAKE_GATEWAY_ROUTES = [
        '/payments/fake/pay' => ['GET'],
        '/api/payments/fake/ipn' => ['POST'],
    ];

    /** Chỉ có khi VNPay (sandbox) được bật ngoài production. */
    private const VNPAY_ROUTES = [
        '/api/payments/vnpay/ipn' => ['GET'],
    ];

    /** Chỉ có khi payOS được bật; production còn cần `allow_production` (Q22). */
    private const PAYOS_ROUTES = [
        '/api/payments/payos/webhook' => ['POST'],
    ];

    /** @return list<string> rỗng ⇒ path không tồn tại */
    public static function for(string $rawPath): array
    {
        $routes = self::ROUTES
            + (self::fakeGatewayEnabled() ? self::FAKE_GATEWAY_ROUTES : [])
            + (self::vnpayEnabled() ? self::VNPAY_ROUTES : [])
            + (self::payosEnabled() ? self::PAYOS_ROUTES : []);

        return $routes[$rawPath] ?? [];
    }

    /** Đọc config lúc chạy để `route:cache` không đóng băng quyết định. */
    public static function fakeGatewayEnabled(): bool
    {
        return self::sandboxProviderEnabled('fake');
    }

    public static function vnpayEnabled(): bool
    {
        return self::sandboxProviderEnabled('vnpay');
    }

    public static function payosEnabled(): bool
    {
        return in_array('payos', (array) config('cinema.app.payment.enabled_providers'), true)
            && PaymentGatewayRegistry::payosAllowed(
                (string) config('cinema.app.app_env'),
                (array) config('cinema.app.payment.payos')
            );
    }

    private static function sandboxProviderEnabled(string $provider): bool
    {
        return config('cinema.app.app_env') !== 'production'
            && in_array($provider, (array) config('cinema.app.payment.enabled_providers'), true);
    }
}
