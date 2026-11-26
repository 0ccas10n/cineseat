<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\VisitorService;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use ValueError;

final class EnforceAuthAbsoluteLifetime
{
    private const STARTED_AT_FORMAT = 'Y-m-d H:i:s.u';

    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check() && $this->hasExpired($request->session()->get(VisitorService::AUTH_STARTED_AT))) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $next($request);
    }

    private function hasExpired(mixed $marker): bool
    {
        // Thiếu mốc đăng nhập thì không thể xác định hạn tối đa của phiên.
        if (!is_string($marker)) {
            return true;
        }

        try {
            $startedAt = DateTimeImmutable::createFromFormat(self::STARTED_AT_FORMAT, $marker, new DateTimeZone('UTC'));
        } catch (ValueError) {
            return true;
        }

        if ($startedAt === false || $startedAt->format(self::STARTED_AT_FORMAT) !== $marker) {
            return true;
        }

        $ttl = (int) config('cinema.app.session.ttl_auth_absolute_seconds');

        $now = CarbonImmutable::now('UTC');

        // Mốc ở tương lai là payload bị sửa hoặc lệch đồng hồ, không được kéo dài phiên.
        if ($startedAt > $now) {
            return true;
        }

        // Đủ đúng TTL đã tính là hết hạn.
        return $startedAt <= $now->subSeconds($ttl);
    }
}
