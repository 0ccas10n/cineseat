<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use PDO;

/**
 * AuthFixtureTrait — helper riêng cho test Auth (đợt Identity/Auth).
 *
 * KHÔNG sửa Wave1SeedTest — trait này cung cấp các helper cần thiết mà
 * KHÔNG phụ thuộc fixture seed có sẵn.
 *
 * Quy tắc:
 * - Mọi test dùng DB `cinema_booking_test`. Guard `SELECT DATABASE()` ngay
 *   trong setUp trait (chạy trước khi setUp của class con).
 * - Cleanup dữ liệu do test tạo (KHÔNG đụng fixture seed từ phiên trước).
 *   KHÔNG dùng `DELETE WHERE id > baselineId`: điều kiện này xóa theo phạm vi
 *   id có thể trùng dữ liệu từ test khác / concurrent. Test PHẢI track id
 *   user + session do chính nó tạo, cleanup trong tearDown theo thứ tự FK
 *   (session trước, user sau) bằng id cụ thể.
 */
trait AuthFixtureTrait
{
    private ?PDO $authPdo = null;

    /** @var list<int> session ids tạo trong test (cleanup trong tearDown) */
    private array $authSessionIds = [];

    /** @var list<int> user ids tạo trong test (cleanup trong tearDown) */
    private array $authUserIds = [];

    /**
     * Mở PDO trỏ `cinema_booking_test` + verify SELECT DATABASE().
     * Gọi từ setUp() của test class.
     */
    protected function initAuthPdo(): void
    {
        if ($this->authPdo instanceof PDO) {
            return;
        }
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $this->authPdo = new PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $actual = (string) $this->authPdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            'cinema_booking_test',
            $actual,
            'BẮT BUỘC chạy trên cinema_booking_test. Đang ở: ' . $actual
        );

        // Read-only check: verify bảng `auth_rate_limits` + UNIQUE KEY
        // `uq_auth_rate_limits_window` đã có (caller chịu trách nhiệm tạo qua
        // migrator trước khi chạy test). KHÔNG tự ALTER/CREATE schema.
        $this->assertAuthRateLimitSchemaReady();
    }

    /**
     * Fail-closed guard for tests that may write admin fixtures.
     */
    protected function assertVerifyDatabaseIdentity(): void
    {
        $expectedServerUuid = getenv('CINEMA_VERIFY_SERVER_UUID');
        if (!is_string($expectedServerUuid) || $expectedServerUuid === '') {
            $this->fail('CINEMA_VERIFY_SERVER_UUID must be explicitly set to the verify server UUID.');
        }

        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D',
            $expectedServerUuid,
            'CINEMA_VERIFY_SERVER_UUID must be a canonical lowercase UUID.'
        );

        $identity = $this->authPdo()->query(
            'SELECT DATABASE() AS database_name,
                    CURRENT_USER() AS `current_user`,
                    VERSION() AS version,
                    @@server_uuid AS server_uuid'
        )->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($identity);
        $this->assertSame('cinema_booking_test', $identity['database_name']);
        $this->assertSame('cinema_app@%', $identity['current_user']);
        $this->assertSame('8.4.13', $identity['version']);
        $this->assertSame($expectedServerUuid, $identity['server_uuid']);
    }

    /**
     * Read-only check: bảng `auth_rate_limits` + UNIQUE KEY 4-cột đã có.
     * KHÔNG ALTER/CREATE. Throw exception mô tả nếu thiếu.
     */
    private function assertAuthRateLimitSchemaReady(): void
    {
        $hasTable = (int) $this->authPdo->query(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = "auth_rate_limits"'
        )->fetchColumn();
        if ($hasTable === 0) {
            throw new \RuntimeException(
                'Schema thiếu bảng `auth_rate_limits`. '
                . 'Apply migration `2026_10_20_005_auth_rate_limits` qua `php artisan migrate` '
                . 'trên `cinema_booking_test` (đã guard tên DB ở migrator).'
            );
        }
        $idxCount = (int) $this->authPdo->query(
            'SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE()
               AND table_name = "auth_rate_limits"
               AND index_name = "uq_auth_rate_limits_window"'
        )->fetchColumn();
        if ($idxCount !== 4) {
            throw new \RuntimeException(
                'Schema `auth_rate_limits` thiếu UNIQUE KEY `uq_auth_rate_limits_window` '
                . '(4-cột action,scope,scope_key,window_start). '
                . 'Không tự sửa tại đây — chạy migration mới (DDL đề xuất) hoặc apply '
                . 'thủ công. Migration `2026_10_20_005_auth_rate_limits` ban đầu '
                . 'DÙNG DDL không idempotent trên volume đã tồn tại.'
            );
        }
    }

    public function authPdo(): PDO
    {
        $this->initAuthPdo();
        return $this->authPdo;
    }

    /**
     * Sinh sid_hash hex 64 từ secret 32 byte ngẫu nhiên.
     * Test dùng helper này thay vì gọi SHA-256 trực tiếp để dỡ mock.
     */
    public function makeSidHash(): string
    {
        return hash('sha256', bin2hex(random_bytes(32)));
    }

    /**
     * Track session id do test tạo để cleanup chính xác.
     * Idempotent (trùng id chỉ thêm một lần).
     */
    protected function trackSessionId(int $id): void
    {
        if (!in_array($id, $this->authSessionIds, true)) {
            $this->authSessionIds[] = $id;
        }
    }

    /**
     * Track user id do test tạo để cleanup chính xác.
     */
    protected function trackUserId(int $id): void
    {
        if (!in_array($id, $this->authUserIds, true)) {
            $this->authUserIds[] = $id;
        }
    }

    /**
     * Cleanup chính xác: xoá session trước (FK), xoá user sau.
     * Theo id cụ thể track được — KHÔNG đụng row khác.
     */
    protected function cleanupTracked(): void
    {
        if ($this->authSessionIds !== []) {
            $placeholders = implode(',', array_fill(0, count($this->authSessionIds), '?'));
            $this->authPdo()->prepare(
                "DELETE FROM user_sessions WHERE id IN ({$placeholders})"
            )->execute($this->authSessionIds);
            $this->authSessionIds = [];
        }
        if ($this->authUserIds !== []) {
            $placeholders = implode(',', array_fill(0, count($this->authUserIds), '?'));
            // FK fk_user_roles_user RESTRICT: phải xóa user_roles trước.
            $this->authPdo()->prepare(
                "DELETE FROM user_roles WHERE user_id IN ({$placeholders})"
            )->execute($this->authUserIds);
            $this->authPdo()->prepare(
                "DELETE FROM users WHERE id IN ({$placeholders})"
            )->execute($this->authUserIds);
            $this->authUserIds = [];
        }
    }

    /**
     * Cleanup user_sessions theo sid_hash do test tạo (giữ nguyên cho test
     * dùng UserSession::create trực tiếp khi chưa biết id).
     * KHÔNG đụng các row pre-existing.
     */
    protected function cleanupSessionsBySidHash(array $sidHashes): void
    {
        if ($sidHashes === []) {
            return;
        }
        $driver = $this->authPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $where = $driver === 'mysql' ? 'HEX(sid_hash)' : 'sid_hash';
        $placeholders = implode(',', array_fill(0, count($sidHashes), '?'));
        $stmt = $this->authPdo()->prepare(
            "DELETE FROM user_sessions WHERE {$where} IN ({$placeholders})"
        );
        $stmt->execute($sidHashes);
    }

    /**
     * Đếm số session còn trong DB (dùng để sanity-check không phá fixture).
     */
    protected function countSessions(): int
    {
        return (int) $this->authPdo()
            ->query('SELECT COUNT(*) FROM user_sessions')
            ->fetchColumn();
    }

    /**
     * Lấy row session theo sid_hash (raw, không filter revoked).
     * Trả null nếu không thấy. `sid_hash` trả về dạng hex (HEX() trên MySQL).
     */
    protected function fetchSessionRaw(string $sidHash): ?array
    {
        $driver = $this->authPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $where = $driver === 'mysql' ? 'HEX(sid_hash) = ?' : 'sid_hash = ?';
        $stmt = $this->authPdo()->prepare(
            "SELECT * FROM user_sessions WHERE {$where}"
        );
        $stmt->execute([$sidHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Seed user fixture với role mặc định. CHỈ dùng cho test — KHÔNG gọi
     * ở production code.
     *
     * Trả user_id. Insert `users` + `user_roles` riêng (không transaction
     * ở đây — AuthService quản lý transaction trong register flow). Nếu
     * roleCode không tồn tại, throw.
     */
    public function seedUserFixture(
        string $email,
        string $password = 'Test1234?',
        string $fullName = 'Test User',
        ?string $phone = null,
        string $roleCode = 'customer'
    ): int {
        $normalized = strtolower(trim($email));
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $roleId = $this->getRoleId($roleCode);
        if ($roleId === 0) {
            throw new \RuntimeException("seedUserFixture: role '{$roleCode}' not found");
        }
        $this->authPdo()->prepare(
            'INSERT INTO users (email, password_hash, full_name, phone, status,
                                created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$normalized, $hash, $fullName, $phone, 'active']);
        $userId = (int) $this->authPdo()->lastInsertId();
        $this->authPdo()->prepare(
            'INSERT INTO user_roles (user_id, role_id, created_at)
             VALUES (?, ?, UTC_TIMESTAMP(6))'
        )->execute([$userId, $roleId]);
        return $userId;
    }

    /**
     * Cleanup user theo id — theo thứ tự FK (user_sessions → user_roles
     * → users).
     */
    public function cleanupUser(int $userId): void
    {
        $this->authPdo()->prepare('DELETE FROM user_sessions WHERE user_id = ?')
            ->execute([$userId]);
        $this->authPdo()->prepare('DELETE FROM user_roles WHERE user_id = ?')
            ->execute([$userId]);
        $this->authPdo()->prepare('DELETE FROM users WHERE id = ?')
            ->execute([$userId]);
    }

    /**
     * Lấy session user_sessions mới nhất (theo created_at DESC). Nếu
     * `$userId` != null → filter theo user_id.
     *
     * @return array<string,mixed>|null
     */
    public function currentSession(?int $userId = null): ?array
    {
        $sql = 'SELECT * FROM user_sessions';
        $params = [];
        if ($userId !== null) {
            $sql .= ' WHERE user_id = ?';
            $params[] = $userId;
        }
        $sql .= ' ORDER BY id DESC LIMIT 1';
        $stmt = $this->authPdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Lấy role_id theo code. Trả 0 nếu không tìm thấy.
     */
    public function getRoleId(string $code): int
    {
        $stmt = $this->authPdo()->prepare('SELECT id FROM roles WHERE code = ?');
        $stmt->execute([$code]);
        $id = $stmt->fetchColumn();
        return $id === false ? 0 : (int) $id;
    }
}