<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use PDOException;

final class AttemptLimiter
{
    /** @param string $scope tách bucket của cùng action (vd. cổng thanh toán); rỗng ⇒ không tách */
    public function hit(string $action, string $ip, ?int $visitorId, ?string $email, string $scope = ''): void
    {
        $limits = config("cinema.app.rate_limit.$action");
        $prefix = $scope === '' ? $action : "$action:$scope";
        $buckets = [];
        // Action không khai `per_session` (IPN) không đọc phiên.
        if (isset($limits['per_session'])) {
            $sessionId = $visitorId ?? session()->getId();
            $buckets['per_session'] = "$prefix:session:$sessionId";
        }

        if ($ip !== '') {
            $buckets['per_ip'] = "$prefix:ip:$ip";
            $normalizedEmail = strtolower(trim($email ?? ''));
            if ($normalizedEmail !== '' && isset($limits['per_email_ip'])) {
                $emailHash = hash('sha256', $normalizedEmail);
                $buckets['per_email_ip'] = "$action:email_ip:$emailHash:$ip";
            }
        }

        try {
            foreach ($buckets as $scope => $key) {
                if (RateLimiter::tooManyAttempts($key, $limits[$scope])) {
                    throw new TooManyRequestsException(max(1, RateLimiter::availableIn($key)));
                }
            }

            // shortcut: DatabaseStore tăng từng bucket nguyên tử, nhưng các request đồng thời có thể cùng qua bước kiểm; dùng admission nguyên tử trên cả nhóm nếu cần giới hạn cứng.
            foreach ($buckets as $key) {
                RateLimiter::hit($key, $limits['window_seconds']);
            }
        } catch (PDOException $e) {
            // Chỉ lỗi storage của cache database thành 503; lỗi lập trình vẫn nổi lên handler.
            throw new ServiceUnavailableException(previous: $e);
        }
    }

    /**
     * Canonicalize IP từ REMOTE_ADDR, không tin forwarded header (chuyển nguyên từ RateLimitService cũ).
     * IPv4 giữ nguyên; IPv6 hợp lệ → dạng rút gọn của inet_ntop; `::ffff:a.b.c.d` → IPv4. Thiếu/rỗng/sai → null.
     */
    public static function canonicalizeIp(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $ip = trim($raw);
        if ($ip === '') {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $ip;
        }
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return null;
        }
        // ::ffff:a.b.c.d — 10 byte 0 + 2 byte FF rồi tới 4 byte IPv4.
        if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $v4 = inet_ntop(substr($packed, 12));
            return $v4 === false ? null : $v4;
        }
        // Rút gọn để các cách viết khác nhau của cùng một IPv6 chung một bucket.
        $compact = inet_ntop($packed);
        return $compact === false ? null : $compact;
    }
}
