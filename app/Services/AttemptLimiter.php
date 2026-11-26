<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use PDOException;

final class AttemptLimiter
{
    public function hit(string $action, string $ip, ?int $visitorId, ?string $email): void
    {
        $limits = config("cinema.app.rate_limit.$action");
        $sessionId = $visitorId ?? session()->getId();
        $buckets = ['per_session' => "$action:session:$sessionId"];

        if ($ip !== '') {
            $buckets['per_ip'] = "$action:ip:$ip";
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
}
