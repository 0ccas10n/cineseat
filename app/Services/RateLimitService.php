<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;
use App\Legacy\Models\AuthRateLimit;
use App\Legacy\Models\User;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * RateLimitService — fixed window rate limit cho login/register.
 *
 * Quy tắc (đã chốt RL-1..RL-9):
 * - Service tự sở hữu transaction ngắn. Nếu PDO đã có transaction → từ chối
 *   TRƯỚC mọi ghi dữ liệu; không tham gia / commit / rollback của caller.
 * - Một mốc thời gian lấy từ DB cho toàn bộ lần kiểm tra; windowStart,
 *   windowEnd và Retry-After đều tính từ mốc đó.
 * - Thứ tự khóa cố định: session → ip → email_ip.
 * - Upsert + đọc count bằng đầy đủ unique key (action, scope, scope_key, window_start).
 * - Bất kỳ scope nào vượt ngưỡng → rollback TOÀN BỘ increment.
 * - Lỗi storage → rollback transaction do service sở hữu, ném 503.
 * - Cleanup tách khỏi khối admission; lỗi cleanup không đổi admission đã commit.
 *
 * Fixed window: có thể burst ~2x quota tại ranh giới window. KHÔNG phải rolling window.
 */
final class RateLimitService
{
    public const SCOPE_SESSION = 'session';
    public const SCOPE_IP = 'ip';
    public const SCOPE_EMAIL_IP = 'email_ip';

    /** Thứ tự khóa cố định — không đổi (tránh deadlock khi nhiều scope cùng chạm). */
    private const LOCK_ORDER = [self::SCOPE_SESSION, self::SCOPE_IP, self::SCOPE_EMAIL_IP];

    private const RETENTION_SECONDS = 3600;
    private const CLEANUP_BATCH = 1000;
    private const CLEANUP_INTERVAL_SECONDS = 10;

    /** @var array<string, array{window_seconds:int, per_session:int, per_ip:int, per_email_ip:int}> */
    private readonly array $config;

    /**
     * @param array<string, array{window_seconds:int, per_session:int, per_ip:int, per_email_ip:int}> $config
     */
    public function __construct(
        private readonly Database $database,
        array $config
    ) {
        $this->config = $config;
    }

    /**
     * Admission check cho một request.
     *
     * @param Request    $request
     * @param string     $action 'login'|'register'
     * @param array|null $sessionRow Row từ SessionManager::lookup() đã verify active;
     *                               null (cookie giả / lookup fail) → skip session scope
     *
     * @throws TooManyRequestsException   429 khi vượt quota
     * @throws ServiceUnavailableException 503 khi storage lỗi hoặc caller đang giữ transaction
     */
    public function check(Request $request, string $action, ?array $sessionRow): void
    {
        $limits = $this->limitsFor($action);
        $pdo = $this->database->pdo();

        // Refuse TRƯỚC mọi ghi dữ liệu nếu caller đang giữ transaction.
        if ($pdo->inTransaction()) {
            throw new ServiceUnavailableException(
                'Rate limit cannot run inside a caller-owned transaction'
            );
        }

        // Một mốc thời gian từ DB cho toàn bộ lần kiểm tra.
        $now = $this->dbNow($pdo);
        $windowSeconds = (int) $limits['window_seconds'];
        $nowUnix = (int) $now->format('U');
        $windowStartUnix = intdiv($nowUnix, $windowSeconds) * $windowSeconds;
        $windowEndUnix = $windowStartUnix + $windowSeconds;
        $windowStart = (new DateTimeImmutable('@' . $windowStartUnix))
            ->setTimezone(new DateTimeZone('UTC'));

        // Scope không xác định được → skip scope đó (KHÔNG để request mất
        // toàn bộ bảo vệ): IP hỏng → bỏ ip + email_ip, session vẫn chạy.
        $keys = $this->scopeKeys($request, $sessionRow);

        $model = new AuthRateLimit($this->database);
        $pdo->beginTransaction();
        try {
            foreach (self::LOCK_ORDER as $scope) {
                if (!array_key_exists($scope, $keys)) {
                    continue;
                }
                $count = $model->hitAndCount($action, $scope, $keys[$scope], $windowStart);
                if ($count > (int) $limits['per_' . $scope]) {
                    $pdo->rollBack();
                    throw new TooManyRequestsException(
                        max(1, $windowEndUnix - $nowUnix),
                        sprintf('Rate limit exceeded for scope %s', $scope)
                    );
                }
            }
            $pdo->commit();
        } catch (TooManyRequestsException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (PDOException) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new ServiceUnavailableException('Rate limit storage unavailable');
        }

        // Admission đã commit → cleanup chạy ngoài transaction, lỗi bị nuốt.
        $this->maybeCleanup($model, $now);
    }

    /**
     * @param Request    $request
     * @param array|null $sessionRow
     * @return array<string,string> scope => scope_key (bỏ scope không xác định được)
     */
    private function scopeKeys(Request $request, ?array $sessionRow): array
    {
        $keys = [];

        $sessionId = $sessionRow['id'] ?? null;
        if ($sessionId !== null) {
            $keys[self::SCOPE_SESSION] = (string) $sessionId;
        }

        $canonicalIp = self::canonicalizeIp($request->getClientIp());
        if ($canonicalIp !== null) {
            $keys[self::SCOPE_IP] = $canonicalIp;

            $email = $request->getInput('email');
            $normalized = User::normalizeEmail(is_scalar($email) ? (string) $email : '');
            if ($normalized !== '') {
                $keys[self::SCOPE_EMAIL_IP] = hash('sha256', $normalized . '|' . $canonicalIp);
            }
        }

        return $keys;
    }

    /**
     * Canonicalize client IP từ REMOTE_ADDR. KHÔNG tin forwarded headers.
     * IPv4 giữ nguyên; IPv6 giữ nguyên dạng hợp lệ; IPv4-mapped IPv6
     * (::ffff:a.b.c.d) → IPv4. Thiếu / rỗng / không hợp lệ → null.
     *
     * Public static để test trực tiếp: đây là hàm thuần, không I/O.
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
        return $ip;
    }

    /**
     * email_ip key = sha256(email_normalized . '|' . canonical_ip).
     * Email rỗng sau normalize → null (skip). Email sai định dạng nhưng
     * không rỗng → vẫn hash.
     *
     * Public static để test trực tiếp.
     */
    public static function emailIpKey(string $email, string $canonicalIp): ?string
    {
        $normalized = User::normalizeEmail($email);
        if ($normalized === '') {
            return null;
        }
        return hash('sha256', $normalized . '|' . $canonicalIp);
    }

    /** Mốc thời gian UTC từ DB — KHÔNG dùng đồng hồ PHP. */
    private function dbNow(PDO $pdo): DateTimeImmutable
    {
        try {
            $stmt = $pdo->query('SELECT UTC_TIMESTAMP(6)');
            $raw = $stmt === false ? false : $stmt->fetchColumn();
        } catch (PDOException) {
            throw new ServiceUnavailableException('Rate limit could not read DB clock');
        }
        if (!is_string($raw) || $raw === '') {
            throw new ServiceUnavailableException('Rate limit could not read DB clock');
        }
        $utc = new DateTimeZone('UTC');
        $now = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $raw, $utc)
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, $utc);
        if ($now === false) {
            throw new ServiceUnavailableException('Rate limit could not parse DB clock');
        }
        return $now;
    }

    /**
     * @return array{window_seconds:int, per_session:int, per_ip:int, per_email_ip:int}
     */
    private function limitsFor(string $action): array
    {
        if (!array_key_exists($action, $this->config)) {
            throw new \InvalidArgumentException("Unknown rate limit action: {$action}");
        }
        return $this->config[$action];
    }

    /**
     * Cleanup bucket đã hết hạn, SAU khi admission commit và NGOÀI transaction.
     *
     * Trigger deterministic: `unix % 10 === 0` tính từ đồng hồ DB của chính
     * request đó — không dùng state tồn tại xuyên request (stateless), nên
     * mỗi request chỉ cần so chính giây hiện tại.
     *
     * Lỗi cleanup bị nuốt: admission đã commit không bị rollback, không 503.
     */
    private function maybeCleanup(AuthRateLimit $model, DateTimeImmutable $now): void
    {
        if (((int) $now->format('U')) % self::CLEANUP_INTERVAL_SECONDS !== 0) {
            return;
        }
        try {
            $model->cleanupExpired(
                $now->modify('-' . self::RETENTION_SECONDS . ' seconds')
            );
        } catch (\Throwable) {
            // Cleanup lỗi không ảnh hưởng admission.
        }
    }
}