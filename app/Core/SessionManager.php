<?php

declare(strict_types=1);

namespace App\Core;

use App\Legacy\Models\UserSession;
use DateTimeImmutable;
use DateTimeZone;

/**
 * SessionManager — quản lý vòng đời session: tạo, lookup, rotate, revoke, refresh.
 *
 * KHÔNG là singleton. 1 instance / request.
 *
 * Quy tắc:
 * - Cookie chứa `session_secret` (64 hex = 32 byte random_bytes).
 * - DB lưu `sid_hash = SHA-256(secret)` (BINARY(32) / VARCHAR 64 hex).
 * - TTL:
 *   - Idle: `expires_at` (tính bằng PHP UTC time).
 *     Guest: 24h. Auth: 24h.
 *   - Absolute (chỉ auth): `auth_started_at` trong payload JSON
 *     dạng `Y-m-d H:i:s.u` (UTC). Check:
 *     `auth_started_at + 7d > now`.
 *     Refresh idle KHÔNG đổi `auth_started_at`.
 * - Rotate: giữ `user_sessions.id` ổn định.
 * - KHÔNG tự ý cấp guest mới khi storage lỗi — throw PDOException.
 * - KHÔNG in raw secret/token/CSRF.
 */
final class SessionManager
{
    private const UTC_ISO = 'Y-m-d H:i:s.u';

    /** @var array<string, mixed> */
    private array $sessionConfig;

    public function __construct(
        private readonly Database $database,
        array $sessionConfig
    ) {
        $this->sessionConfig = $sessionConfig + [
            'cookie_name' => 'cinema_session',
            'ttl_guest_idle_seconds' => 86400,
            'ttl_auth_idle_seconds' => 86400,
            'ttl_auth_absolute_seconds' => 604800,
            'app_env' => 'development',
        ];
    }

    /**
     * Đọc secret từ cookie request.
     */
    public function getSessionSecret(Request $request): ?string
    {
        $name = $this->sessionConfig['cookie_name'];
        return $request->getCookie($name);
    }

    /**
     * Lookup session theo sid_hash. Trả null nếu:
     * - Không thấy / revoked_at IS NOT NULL.
     * - Hết idle TTL.
     * - Auth hết absolute TTL (auth_started_at không hợp lệ / hết hạn).
     *
     * KHÔNG tự ý cấp guest mới — caller quyết định.
     *
     * @throws \PDOException nếu DB lỗi (bubble up)
     */
    public function lookup(string $sidHash): ?array
    {
        $userSession = $this->userSessionModel();
        $row = $userSession->findByHash($sidHash);
        if ($row === null) {
            return null;
        }
        if (!$this->isIdleValid((string) $row['expires_at'])) {
            return null;
        }
        if ($row['user_id'] !== null) {
            $startedAt = $this->getAuthStartedAtFromPayload($row['payload']);
            if (!$this->isAbsoluteValid($startedAt)) {
                return null;
            }
        }
        return $row;
    }

    /**
     * Tạo session mới.
     *
     * @return array{secret: string, sidHash: string, id: int}
     */
    public function createSession(?int $userId, Request $request): array
    {
        $secret = bin2hex(random_bytes(32));
        $sidHash = hash('sha256', $secret);
        $payload = $this->buildPayload($userId);
        $expiresAt = $this->buildExpiresAt($userId);
        $id = $this->userSessionModel()->create(
            $userId,
            $sidHash,
            $payload,
            $expiresAt
        );
        return ['secret' => $secret, 'sidHash' => $sidHash, 'id' => $id];
    }

    /**
     * Rotate session (kịch bản 2 — giữ id ổn định).
     *
     * Compare-and-set với expectedSidHash: chỉ rotate khi row hiện tại
     * có `sid_hash = expectedSidHash` (request vừa xác thực) VÀ chưa bị
     * revoke VÀ idle chưa hết VÀ (nếu là auth session) absolute chưa hết.
     * Đây là guard chính chống stale writer: caller phải tiết ra được
     * secret/hash hiệu lực mới được phép xoay session.
     *
     * Pre-check absolute (auth session): đọc `auth_started_at` qua
     * `findByIdAndSidHash` (chỉ trả row khi sid_hash khớp → caller phải
     * chứng minh đang giữ secret hiệu lực trước khi đọc payload).
     * Nếu absolute hết → throw RuntimeException.
     *
     ** Bảo toàn auth_started_at + merge payload — SessionManager là nơi
     ** DUY NHẤT quyết định marker / csrf / metadata. Caller truyền
     ** `$newPayload` chỉ như input; SessionManager parse nó nhưng KHÔNG
     ** lấy `auth_started_at` hay `csrf` từ đó. Lý do:
     ** - auth_started_at: caller không được reset/kéo dài deadline. Auth
     **   → auth phải giữ mốc cũ; guest → auth tự tạo = now.
     ** - csrf: chống CSRF fixation (caller set csrf đã biết trước login).
     **   Luôn giữ csrf từ payload đã xác thực (existing).
     ** - metadata (cart_id, ...): giữ nguyên từ existing (KHÔNG lấy từ
     **   incoming — incoming có thể chứa key tùy ý).
     ** - Auth session thiếu/sai auth_started_at: fail-closed (throw), KHÔNG
     **   tự tạo marker mới để "cứu" phiên.
     *
     * Throw nếu session đã bị revoke, idle expired, absolute expired,
     * sid_hash không khớp hoặc auth thiếu auth_started_at hợp lệ.
     * Caller phải lookup lại và tạo session mới.
     *
     * @return array{secret: string, sidHash: string, id: int}
     * @throws \RuntimeException nếu session không đủ điều kiện rotate
     */
    public function rotateSession(
        int $sessionId,
        string $expectedSidHash,
        int $userId,
        string $newPayload,
        Request $request
    ): array {
        // Pre-check: chỉ đọc payload khi sid_hash khớp.
        $current = $this->userSessionModel()->findByIdAndSidHash(
            $sessionId,
            $expectedSidHash
        );
        if ($current === null) {
            throw new \RuntimeException(
                'Session cannot be rotated: revoked, idle-expired, or stale writer'
            );
        }

        $existingPayload = is_string($current['payload']) ? $current['payload'] : null;
        $existingDecoded = $this->decodePayloadArray($existingPayload);
        $existingUserId = $current['user_id'] !== null ? (int) $current['user_id'] : null;

        // Fail-closed cho auth session thiếu/sai auth_started_at (chính sách
        // cũ từ spec). Nếu phiên auth không có marker hợp lệ → không tự
        // ý tạo marker mới, throw.
        if ($existingUserId !== null) {
            $existingMarker = $existingDecoded['auth_started_at'] ?? null;
            if (!$this->isAbsoluteValid(is_string($existingMarker) ? $existingMarker : null)) {
                throw new \RuntimeException(
                    'Session cannot be rotated: absolute expired or missing/invalid auth_started_at'
                );
            }
            // Tính absolute deadline từ marker gốc (đã verify) để truyền
            // xuống model. Model so sánh deadline này với giờ DB ngay
            // trong UPDATE, đóng race window khi idle còn hạn nhưng
            // absolute đã qua.
            $absoluteDeadline = $this->computeAbsoluteDeadline($existingMarker);
        } else {
            $absoluteDeadline = null;
        }

        // Build payload mới theo chính sách SessionManager:
        // - csrf: giữ từ existing (parse hợp lệ + là hex 32 char) HOẶC
        //   generate mới nếu thiếu/sai.
        // - auth_started_at: KHÔNG lấy từ caller.
        //   Auth rotate: giữ marker cũ (đã verified ở trên).
        //   Guest → auth: tạo marker mới = now.
        //   → guest: xóa marker.
        // - metadata khác: giữ từ existing, KHÔNG lấy từ incoming.
        $merged = [];
        foreach ($existingDecoded as $k => $v) {
            if ($k === 'csrf' || $k === 'auth_started_at') {
                continue;
            }
            $merged[$k] = $v;
        }
        $existingCsrf = $existingDecoded['csrf'] ?? null;
        if (is_string($existingCsrf) && $this->isValidHexToken($existingCsrf)) {
            $merged['csrf'] = $existingCsrf;
        } else {
            $merged['csrf'] = bin2hex(random_bytes(16));
        }
        if ($userId !== null) {
            if ($existingUserId !== null) {
                // Auth → auth: giữ marker cũ (đã valid ở pre-check).
                $merged['auth_started_at'] = $existingDecoded['auth_started_at'];
            } else {
                // Guest → auth: tạo marker mới = now.
                $merged['auth_started_at'] = $this->utcNow()->format(self::UTC_ISO);
            }
        }
        // → guest (userId === null): KHÔNG có auth_started_at.

        $finalPayload = json_encode($merged, JSON_THROW_ON_ERROR);

        $secret = bin2hex(random_bytes(32));
        $sidHash = hash('sha256', $secret);
        $newExpiresAt = $this->buildExpiresAt($userId);
        $ok = $this->userSessionModel()->rotate(
            $sessionId,
            $expectedSidHash,
            $sidHash,
            $userId,
            $finalPayload,
            $newExpiresAt,
            $absoluteDeadline
        );
        if (!$ok) {
            // Race: pre-check OK nhưng UPDATE thất bại. KHÔNG phát secret.
            throw new \RuntimeException(
                'Session cannot be rotated: revoked, idle-expired, or stale writer'
            );
        }
        return ['secret' => $secret, 'sidHash' => $sidHash, 'id' => $sessionId];
    }

    /**
     * Thu hồi session.
     */
    public function revokeSession(int $sessionId): bool
    {
        return $this->userSessionModel()->revoke($sessionId);
    }

    /**
     * Touch idle expiry. Compare-and-set với expectedSidHash: chỉ
     * refresh khi row hiện tại có `sid_hash = expectedSidHash`.
     *
     * Auth session: PHẢI check absolute (`auth_started_at + 7d`) trước
     * qua `findByIdAndSidHash` (chỉ trả row khi sid_hash khớp). Nếu
     * absolute đã hết → KHÔNG refresh (kể cả idle còn) — ngược lại
     * session sẽ được "kéo dài" dù absolute đã cạn.
     *
     * @return bool true = refreshed OK; false = session stale/revoked/
     *              idle-expired/absolute-expired
     */
    public function refreshActive(int $sessionId, string $expectedSidHash, bool $isAuth): bool
    {
        $absoluteDeadline = null;
        if ($isAuth) {
            $row = $this->userSessionModel()->findByIdAndSidHash(
                $sessionId,
                $expectedSidHash
            );
            if ($row === null) {
                return false;
            }
            $marker = $this->getAuthStartedAtFromPayload($row['payload']);
            if (!$this->isAbsoluteValid($marker)) {
                return false;
            }
            // Tính absolute deadline từ marker gốc đã xác thực. Model
            // sẽ so sánh deadline này với giờ DB ngay trong UPDATE, đóng
            // race window khi idle còn hạn nhưng absolute đã qua.
            $absoluteDeadline = $this->computeAbsoluteDeadline($marker);
        }
        $ttl = $isAuth
            ? (int) $this->sessionConfig['ttl_auth_idle_seconds']
            : (int) $this->sessionConfig['ttl_guest_idle_seconds'];
        return $this->userSessionModel()->refreshActive(
            $sessionId,
            $expectedSidHash,
            $ttl,
            $absoluteDeadline
        );
    }

    /**
     * Xây Set-Cookie string tự động theo app_env (production → bật Secure).
     * Dùng helper này thay vì gọi `buildCookieString($secret, $maxAge, $secure)`
     * thủ công để caller không quên check `isProduction()`.
     *
     * @param string|null $secret secret rỗng = clear cookie
     * @param int|null    $maxAge null = không set Max-Age (session cookie)
     */
    public function buildCookieStringForEnv(?string $secret, ?int $maxAge = null): string
    {
        return $this->buildCookieString($secret, $maxAge, $this->isProduction());
    }

    /**
     * Xây dựng payload JSON.
     * Guest: `{"csrf": "<32 hex>"}`.
     * Auth:  `{"csrf": "<32 hex>", "auth_started_at": "<UTC ISO>"}`.
     */
    public function buildPayload(?int $userId): string
    {
        $csrf = bin2hex(random_bytes(16));
        if ($userId === null) {
            return json_encode(['csrf' => $csrf], JSON_THROW_ON_ERROR);
        }
        $authStartedAt = $this->utcNow()->format(self::UTC_ISO);
        return json_encode(
            ['csrf' => $csrf, 'auth_started_at' => $authStartedAt],
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * Lấy auth_started_at marker từ payload JSON.
     * Trả null nếu: payload rỗng, JSON lỗi, thiếu key, hoặc không parse được UTC.
     */
    public function getAuthStartedAtFromPayload(?string $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return null;
        }
        try {
            $decoded = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded)) {
            return null;
        }
        $marker = $decoded['auth_started_at'] ?? null;
        if (!is_string($marker)) {
            return null;
        }
        // Marker phải parse được thành UTC datetime.
        $parsed = \DateTimeImmutable::createFromFormat(
            self::UTC_ISO,
            $marker,
            new DateTimeZone('UTC')
        );
        if ($parsed === false) {
            // Thử format không microseconds.
            $parsed = \DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $marker,
                new DateTimeZone('UTC')
            );
        }
        if ($parsed === false) {
            return null;
        }
        return $marker;
    }

    /**
     * Xây dựng Set-Cookie string.
     *
     * @param string|null $secret secret rỗng = clear cookie
     * @param int|null    $maxAge  null = không set Max-Age (session cookie)
     */
    public function buildCookieString(
        ?string $secret,
        ?int $maxAge = null,
        bool $secure = false
    ): string {
        $name = (string) $this->sessionConfig['cookie_name'];
        $parts = [
            $name . '=' . ($secret ?? ''),
            'Path=/',
            'HttpOnly',
            'SameSite=Lax',
        ];
        if ($secure) {
            $parts[] = 'Secure';
        }
        if ($maxAge !== null) {
            $parts[] = 'Max-Age=' . $maxAge;
        }
        return implode('; ', $parts);
    }

    public function cookieName(): string
    {
        return (string) $this->sessionConfig['cookie_name'];
    }

    public function isProduction(): bool
    {
        return ($this->sessionConfig['app_env'] ?? '') === 'production';
    }

    /**
     * Decode JSON payload trả về array (rỗng nếu rỗng/lỗi). Dùng cho
     * merge payload qua rotate — KHÔNG chính sách auth/CSRF (chỉ là
     * helper parse).
     *
     * @return array<string, mixed>
     */
    private function decodePayloadArray(?string $payload): array
    {
        if ($payload === null || $payload === '') {
            return [];
        }
        try {
            $decoded = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Check token csrf là hex 32 char (chính sách CsrfService đã đối chiếu).
     */
    private function isValidHexToken(string $token): bool
    {
        return (bool) preg_match('/^[a-f0-9]{32}$/', $token);
    }

    // ---- private helpers ----

    private function userSessionModel(): UserSession
    {
        return new UserSession($this->database);
    }

    private function buildExpiresAt(?int $userId): DateTimeImmutable
    {
        $ttl = $userId === null
            ? (int) $this->sessionConfig['ttl_guest_idle_seconds']
            : (int) $this->sessionConfig['ttl_auth_idle_seconds'];
        return $this->utcNow()->modify('+' . $ttl . ' seconds');
    }

    private function isIdleValid(string $expiresAt): bool
    {
        $exp = $this->parseUtc($expiresAt);
        if ($exp === null) {
            return false;
        }
        return $exp > $this->utcNow();
    }

    /**
     * Check absolute expiry.
     * Marker = UTC datetime string ISO format. Absolute = marker + 7d > now.
     */
    private function isAbsoluteValid(?string $marker): bool
    {
        if ($marker === null) {
            return false;
        }
        $parsed = \DateTimeImmutable::createFromFormat(
            self::UTC_ISO,
            $marker,
            new DateTimeZone('UTC')
        );
        if ($parsed === false) {
            $parsed = \DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $marker,
                new DateTimeZone('UTC')
            );
        }
        if ($parsed === false) {
            return false;
        }
        $absoluteExpiry = $parsed->modify(
            '+' . (int) $this->sessionConfig['ttl_auth_absolute_seconds'] . ' seconds'
        );
        return $this->utcNow() < $absoluteExpiry;
    }

    /**
     * Tính absolute deadline = auth_started_at + ttl_auth_absolute_seconds.
     * Trả về DateTimeImmutable UTC, hoặc null nếu marker không parse được.
     * Deadline này được truyền xuống model để SQL UPDATE so sánh với giờ DB
     * ngay tại thời điểm UPDATE chạy (đóng race window khi idle còn hạn
     * nhưng absolute đã qua).
     */
    private function computeAbsoluteDeadline(?string $marker): ?DateTimeImmutable
    {
        if ($marker === null) {
            return null;
        }
        $parsed = \DateTimeImmutable::createFromFormat(
            self::UTC_ISO,
            $marker,
            new DateTimeZone('UTC')
        );
        if ($parsed === false) {
            $parsed = \DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $marker,
                new DateTimeZone('UTC')
            );
        }
        if ($parsed === false) {
            return null;
        }
        return $parsed->modify(
            '+' . (int) $this->sessionConfig['ttl_auth_absolute_seconds'] . ' seconds'
        );
    }

    private function utcNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Parse MySQL/SQLite DATETIME(6) string thành DateTimeImmutable UTC.
     */
    private function parseUtc(string $dt): ?DateTimeImmutable
    {
        $fmt = strlen($dt) > 19 ? self::UTC_ISO : 'Y-m-d H:i:s';
        $dtz = new DateTimeZone('UTC');
        $dtImmutable = \DateTimeImmutable::createFromFormat($fmt, $dt, $dtz);
        if ($dtImmutable === false) {
            $dtImmutable = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $dt, $dtz);
        }
        if ($dtImmutable === false) {
            return null;
        }
        return $dtImmutable;
    }
}
