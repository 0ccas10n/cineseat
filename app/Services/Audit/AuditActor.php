<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Services\AttemptLimiter;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * AuditActor — ai thực hiện hành động được ghi audit (F1b).
 *
 * Bất biến: `user`/`staff` phải có userId > 0; `guest`/`system` không có userId.
 * `staff` là nhóm back-office cho cả admin và staff (D3): role tại thời điểm hành động
 * không được snapshot, nên không phục dựng được sau khi role của user thay đổi.
 */
final class AuditActor
{
    public const KINDS = ['guest', 'user', 'staff', 'system'];

    private const REQUEST_ID_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';

    /**
     * @throws InvalidArgumentException vi phạm bất biến kind/userId hoặc requestId/IP sai dạng
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?int $userId,
        public readonly ?string $requestId,
        public readonly ?string $ipTruncated,
    ) {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('unknown actor kind');
        }
        $needsUser = $kind === 'user' || $kind === 'staff';
        if ($needsUser && ($userId === null || $userId <= 0)) {
            throw new InvalidArgumentException('user/staff actor requires a positive user id');
        }
        if (!$needsUser && $userId !== null) {
            throw new InvalidArgumentException('guest/system actor must not carry a user id');
        }
        if ($requestId !== null && preg_match(self::REQUEST_ID_PATTERN, $requestId) !== 1) {
            throw new InvalidArgumentException('invalid request id');
        }
        if ($ipTruncated !== null && strlen($ipTruncated) > 45) {
            throw new InvalidArgumentException('ip_truncated too long');
        }
    }

    /** Dựng từ request HTTP: requestId do server sinh, IP lấy REMOTE_ADDR (không tin forwarded header). */
    public static function forRequest(Request $request, string $requestId, string $kind, ?int $userId): self
    {
        $ip = $request->server('REMOTE_ADDR');

        return new self($kind, $userId, $requestId, self::truncateIp(is_string($ip) ? $ip : null));
    }

    /** IPv4 → /24, IPv6 → /48, v4-mapped → như IPv4; không hợp lệ/null → null. Không tin forwarded header. */
    public static function truncateIp(?string $rawIp): ?string
    {
        $ip = AttemptLimiter::canonicalizeIp($rawIp);
        if ($ip === null) {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);
            $parts[3] = '0';
            return implode('.', $parts);
        }
        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return null;
        }
        $truncated = inet_ntop(substr($packed, 0, 6) . str_repeat("\0", 10));
        return $truncated === false ? null : $truncated;
    }
}
