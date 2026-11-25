<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services;

use App\Core\Database;
use App\Core\Request;
use App\Core\SessionManager;
use App\Legacy\Models\Role;
use App\Legacy\Models\User;
use App\Legacy\Models\UserSession;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\AuthRequiredException;
use App\Services\Auth\ForbiddenException;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\ValidationException;
use App\Services\AuthService;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * Unit test AuthService. Theo chính sách:
 * - "Unit mock không là bằng chứng thay đổi DB" — DB-level behavior chứng
 *   minh qua integration test (`AuthServiceIntegrationTest`). Unit test
 *   chỉ cover branch logic + propagation exception.
 * - "Test DB lỗi dùng fault injection phù hợp" — không DSN sai, không
 *   đóng connection giả. Dùng SQLite in-memory + DROP table để trigger
 *   PDOException tại runtime (fault injection hợp lệ, KHÔNG đổi config).
 *
 * SessionManager là `final` — KHÔNG mock được. Unit test chạy SessionManager
 * thật trên SQLite in-memory.
 */
final class AuthServiceTest extends TestCase
{
    private function pdo(bool $withUserSessions = true): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $pdo->exec(
            'CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email VARCHAR(254) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                full_name VARCHAR(150) NOT NULL,
                phone VARCHAR(20) NULL,
                status VARCHAR(16) NOT NULL DEFAULT "active",
                email_verified_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE roles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code VARCHAR(32) NOT NULL UNIQUE,
                name VARCHAR(100) NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE user_roles (
                user_id INTEGER NOT NULL,
                role_id INTEGER NOT NULL,
                created_at TEXT NULL,
                PRIMARY KEY (user_id, role_id)
            )'
        );
        if ($withUserSessions) {
            $pdo->exec(
                'CREATE TABLE user_sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    sid_hash VARCHAR(64) NOT NULL UNIQUE,
                    user_id INTEGER NULL,
                    payload BLOB NULL,
                    expires_at TEXT NOT NULL,
                    revoked_at TEXT NULL,
                    rotated_at TEXT NULL,
                    created_at TEXT NULL,
                    updated_at TEXT NULL
                )'
            );
        }
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('customer', 'Customer')");
        return $pdo;
    }

    private function makeAuthService(\PDO $pdo): AuthService
    {
        $db = new Database(config: null, pdoInject: $pdo);
        return new AuthService(
            $db,
            new SessionManager($db, ['app_env' => 'development']),
            new User($db),
            new UserSession($db),
            new Role($db)
        );
    }

    private function seedUser(
        \PDO $pdo,
        string $email,
        string $plain = 'Test1234?',
        string $status = 'active'
    ): int {
        $hash = password_hash($plain, PASSWORD_BCRYPT, ['cost' => 4]);
        $pdo->prepare(
            'INSERT INTO users (email, password_hash, full_name, status,
                                created_at, updated_at)
             VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
        )->execute([strtolower(trim($email)), $hash, 'T', $status]);
        return (int) $pdo->lastInsertId();
    }

    private function makeRequestWithCookie(string $secret): Request
    {
        return Request::forTest('POST', '/login', [], [], [],
            ['cinema_session' => $secret]);
    }

    // ---- Validation ------------------------------------------------------

    public function testLoginRejectsEmptyEmail(): void
    {
        $auth = $this->makeAuthService($this->pdo());
        $this->expectException(ValidationException::class);
        $auth->login(Request::forTest('POST', '/login'), '', 'Test1234?');
    }

    public function testLoginRejectsEmptyPassword(): void
    {
        $auth = $this->makeAuthService($this->pdo());
        $this->expectException(ValidationException::class);
        $auth->login(
            Request::forTest('POST', '/login'),
            'user@test.local',
            ''
        );
    }

    // ---- Locked account --------------------------------------------------

    public function testLoginLockedAccountRaisesAccountLocked(): void
    {
        $pdo = $this->pdo();
        $this->seedUser($pdo, 'locked@test.local', 'Test1234?', 'locked');
        $auth = $this->makeAuthService($pdo);

        $this->expectException(AccountLockedException::class);
        $auth->login(
            Request::forTest('POST', '/login'),
            'locked@test.local',
            'Test1234?'
        );
    }

    // ---- Already authenticated -------------------------------------------

    public function testLoginAlreadyAuthenticatedThrows(): void
    {
        $pdo = $this->pdo();
        $userId = $this->seedUser($pdo, 'already@test.local');

        // Pre-create auth session để lookup trả row có user_id != null.
        $sessionManager = new SessionManager(
            new Database(config: null, pdoInject: $pdo),
            ['app_env' => 'development']
        );
        $result = $sessionManager->createSession($userId, Request::forTest('GET', '/'));
        $secret = $result['secret'];

        $auth = $this->makeAuthService($pdo);
        $this->expectException(AlreadyAuthenticatedException::class);
        $auth->login(
            $this->makeRequestWithCookie($secret),
            'already@test.local',
            'Test1234?'
        );
    }

    // ---- Storage error — fault injection qua DROP table -----------------

    public function testLoginBubblesServiceUnavailableWhenLookupThrows(): void
    {
        // PDO KHÔNG có user_sessions → lookup query sẽ fail với PDOException
        // "no such table". AuthService phải wrap ServiceUnavailableException.
        $pdo = $this->pdo(withUserSessions: false);
        $this->seedUser($pdo, 'storage@test.local');
        $auth = $this->makeAuthService($pdo);

        // Gọi với cookie để AuthService đi qua nhánh lookup.
        // Lưu ý: getSessionSecret không cần DB, chỉ cần Request. Cookie
        // được set, hash secret → lookup → fail.
        $this->expectException(ServiceUnavailableException::class);
        $auth->login(
            $this->makeRequestWithCookie('some_cookie_secret_value'),
            'storage@test.local',
            'Test1234?'
        );
    }

    public function testLogoutBubblesServiceUnavailableWhenLookupThrows(): void
    {
        $pdo = $this->pdo(withUserSessions: false);
        $auth = $this->makeAuthService($pdo);

        $this->expectException(ServiceUnavailableException::class);
        $auth->logout($this->makeRequestWithCookie('any_secret'));
    }

    public function testGetCurrentUserBubblesServiceUnavailableWhenLookupThrows(): void
    {
        $pdo = $this->pdo(withUserSessions: false);
        $auth = $this->makeAuthService($pdo);

        $this->expectException(ServiceUnavailableException::class);
        $auth->getCurrentUser($this->makeRequestWithCookie('any_secret'));
    }

    // ---- getCurrentUser / requireAuth -----------------------------------

    public function testGetCurrentUserReturnsNullWhenNoCookie(): void
    {
        $auth = $this->makeAuthService($this->pdo());
        $this->assertNull(
            $auth->getCurrentUser(Request::forTest('GET', '/'))
        );
    }

    public function testGetCurrentUserReturnsNullWhenSessionLookupReturnsGuest(): void
    {
        $pdo = $this->pdo();
        $sessionManager = new SessionManager(
            new Database(config: null, pdoInject: $pdo),
            ['app_env' => 'development']
        );
        $result = $sessionManager->createSession(null, Request::forTest('GET', '/'));

        $auth = $this->makeAuthService($pdo);
        $this->assertNull(
            $auth->getCurrentUser($this->makeRequestWithCookie($result['secret']))
        );
    }

    public function testRequireAuthThrowsForGuest(): void
    {
        $auth = $this->makeAuthService($this->pdo());
        $this->expectException(AuthRequiredException::class);
        $auth->requireAuth(Request::forTest('GET', '/'));
    }

    public function testRequireRoleThrowsForbiddenWhenNoMatch(): void
    {
        $pdo = $this->pdo();
        $userId = $this->seedUser($pdo, 'norole@test.local');
        $customerId = (int) $pdo->query("SELECT id FROM roles WHERE code = 'customer'")->fetchColumn();
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')
            ->execute([$userId, $customerId]);

        $sessionManager = new SessionManager(
            new Database(config: null, pdoInject: $pdo),
            ['app_env' => 'development']
        );
        $result = $sessionManager->createSession($userId, Request::forTest('GET', '/'));

        $auth = $this->makeAuthService($pdo);
        $this->expectException(ForbiddenException::class);
        $auth->requireRole(
            $this->makeRequestWithCookie($result['secret']),
            999  // role admin không tồn tại
        );
    }

    public function testRequireRoleAllowsMatchingRole(): void
    {
        $pdo = $this->pdo();
        $userId = $this->seedUser($pdo, 'matchrole@test.local');
        $customerId = (int) $pdo->query("SELECT id FROM roles WHERE code = 'customer'")->fetchColumn();
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')
            ->execute([$userId, $customerId]);

        $sessionManager = new SessionManager(
            new Database(config: null, pdoInject: $pdo),
            ['app_env' => 'development']
        );
        $result = $sessionManager->createSession($userId, Request::forTest('GET', '/'));

        $auth = $this->makeAuthService($pdo);
        $matched = $auth->requireRole(
            $this->makeRequestWithCookie($result['secret']),
            $customerId
        );
        $this->assertSame($userId, (int) $matched['user']['id']);
        $this->assertSame([$customerId], $matched['roles']);
    }

    // ---- Register --------------------------------------------------------

    public function testLoginRotateFailurePropagatesRuntimeExceptionAndDoesNotFallback(): void
    {
        // Regression: rotate thất bại SAU KHI lookup đã resolve guest session
        // hợp lệ. KHÔNG fallback sang createSession — RuntimeException bubble lên.
        //
        // Fault injection: SQLite TRIGGER chặn UPDATE trên đúng session guest.
        // - `lookup` chỉ SELECT → vẫn trả row hợp lệ (guest, còn hạn).
        // - `rotateSession` UPDATE → trigger RAISE(ABORT) → affected=0 →
        //   SessionManager::rotateSession throw RuntimeException.
        // Đây là kịch bản rotate bị từ chối (CAS/revoke/expiry), KHÁC với
        // nhánh "lookup ban đầu trả null" (đã cover bởi
        // testLoginWithoutCookieCreatesNewAuthSession).
        $pdo = $this->pdo();
        $this->seedUser($pdo, 'rotatefail@test.local');

        $sessionManager = new SessionManager(
            new Database(config: null, pdoInject: $pdo),
            ['app_env' => 'development']
        );
        $guest = $sessionManager->createSession(null, Request::forTest('GET', '/'));
        $guestSidHash = $guest['sidHash'];

        // Pre-condition: lookup PHẢI trả row guest hợp lệ trước khi fault.
        $resolved = $sessionManager->lookup($guestSidHash);
        $this->assertNotNull($resolved, 'pre-condition: lookup phải trả guest row');
        $this->assertNull($resolved['user_id'], 'pre-condition: phải là guest');

        // Fault: chặn UPDATE lên session này bằng SQLite TRIGGER.
        // rotate() UPDATE không áp dụng được (PDOException), không phải
        // lỗi storage nhưng vẫn bị từ chối. Nhánh "lookup null" (pre-condition
        // đã pass) khác hoàn toàn. AuthService KHÔNG catch RuntimeException
        // → bubble lên caller. KHÔNG fallback createAuthSession.
        $pdo->exec(
            'CREATE TRIGGER trg_block_rotate BEFORE UPDATE ON user_sessions
             WHEN OLD.id = ' . (int) $guest['id'] . '
             BEGIN SELECT RAISE(ABORT, \'rotate blocked by test trigger\'); END'
        );

        $auth = $this->makeAuthService($pdo);

        // 1. login KHÔNG được trả kết quả thành công.
        try {
            $auth->login(
                $this->makeRequestWithCookie($guest['secret']),
                'rotatefail@test.local',
                'Test1234?'
            );
            $this->fail('rotate thất bại phải throw, KHÔNG được trả login thành công');
        } catch (\RuntimeException $e) {
            // RuntimeException bubble lên — KHÔNG bị AuthService catch thành
            // createAuthSession, KHÔNG bị đổi thành InvalidCredentials.
            $this->assertNotInstanceOf(
                \App\Services\Auth\InvalidCredentialsException::class,
                $e,
                'lỗi rotate KHÔNG được biến thành InvalidCredentialsException'
            );
        }

        // 2. KHÔNG được tạo session mới (fallback createSession).
        $countStmt = $pdo->query('SELECT COUNT(*) FROM user_sessions');
        $this->assertSame(
            1,
            (int) $countStmt->fetchColumn(),
            'KHÔNG được tạo session mới khi rotate bị từ chối'
        );

        // 3. Session của request thắng KHÔNG bị thay đổi.
        $row = $this->currentSessionViaPdo($pdo, $guest['id']);
        $this->assertNotNull($row, 'row session vẫn tồn tại');
        $this->assertNull(
            $row['user_id'],
            'user_id KHÔNG được set khi rotate bị từ chối'
        );
        $this->assertSame(
            $guestSidHash,
            $this->sidHashFromRowHex($pdo, $guest['id']),
            'sid_hash KHÔNG bị đổi khi rotate bị từ chối'
        );
        $this->assertNull(
            $row['rotated_at'],
            'rotated_at KHÔNG được set khi rotate bị từ chối'
        );

        // 4. Guest session vẫn resolve được (không bị phá).
        $this->assertNotNull(
            $sessionManager->lookup($guestSidHash),
            'guest session KHÔNG bị revoke/hỏng khi rotate bị từ chối'
        );
    }

    private function currentSessionViaPdo(\PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM user_sessions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function sidHashFromRowHex(\PDO $pdo, int $id): string
    {
        $stmt = $pdo->prepare('SELECT sid_hash FROM user_sessions WHERE id = ?');
        $stmt->execute([$id]);
        $raw = (string) $stmt->fetchColumn();
        // VARCHAR lưu hex string trực tiếp (không như MySQL BINARY(32) cần HEX()).
        // So sánh case-insensitive.
        return strtolower($raw);
    }

    // ---- Register --------------------------------------------------------

    public function testRegisterRollsBackWhenRoleMissing(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("DELETE FROM roles WHERE code = 'customer'");
        $auth = $this->makeAuthService($pdo);

        try {
            $auth->register(
                'norole@test.local',
                'Test1234?',
                'No Role',
                null
            );
            $this->fail('register khi role thiếu phải throw');
        } catch (ServiceUnavailableException $e) {
            $this->assertStringContainsString('customer', $e->getMessage());
        }

        $stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE email = 'norole@test.local'");
        $this->assertSame(0, (int) $stmt->fetchColumn(),
            'rollback phải xóa user khi role chưa seed');
    }

    public function testRegisterDuplicateEmailRaisesEmailTaken(): void
    {
        $pdo = $this->pdo();
        $auth = $this->makeAuthService($pdo);
        $auth->register('dup@test.local', 'Test1234?', 'First', null);

        $this->expectException(\App\Services\Auth\EmailTakenException::class);
        $auth->register('dup@test.local', 'Other?1234', 'Second', null);
    }

    // ---- Logout behavior ------------------------------------------------

    public function testLogoutReturnsNullSessionWhenNoCookie(): void
    {
        $auth = $this->makeAuthService($this->pdo());
        $this->assertSame(
            ['sessionId' => null],
            $auth->logout(Request::forTest('POST', '/logout'))
        );
    }

    public function testLogoutReturnsNullSessionWhenLookupNull(): void
    {
        $pdo = $this->pdo();
        $auth = $this->makeAuthService($pdo);
        $this->assertSame(
            ['sessionId' => null],
            $auth->logout($this->makeRequestWithCookie('nonexistent_secret'))
        );
    }

    // ---- requireRoleByCode -----------------------------------------------
    //
    // requireRoleByCode(int $userId, string $roleCode): void
    // — nhận userId trực tiếp (caller — RoleMiddleware — đã xác thực session
    //   trước). Không kiểm tra guest tại đây; guest bị chặn ở tầng session.
    //
    // "Guest bị AuthRequiredException trước khi lookup role":
    //   Đây là trách nhiệm của RoleMiddleware (session chain ①②③), KHÔNG của
    //   requireRoleByCode. Gọi requireRoleByCode với userId không có role →
    //   ForbiddenException — không phải AuthRequiredException. Test bên dưới
    //   xác nhận hành vi thực tế của method, không mặc định chữ ký.
    //
    // "Danh sách role yêu cầu rỗng":
    //   API chỉ nhận 1 string roleCode, không có list. roleCode='' → findByCode('')
    //   → null → ServiceUnavailableException (fail-closed). Test cuối xác nhận.

    /**
     * Admin có role 'admin' → requireRoleByCode trả void (không throw).
     */
    public function testRequireRoleByCodeAllowsAdminUser(): void
    {
        $pdo = $this->pdo();
        // Seed role 'admin' (pdo() chỉ seed 'customer' mặc định).
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('admin', 'Admin')");
        $adminRoleId = (int) $pdo->lastInsertId();

        $userId = $this->seedUser($pdo, 'admin@test.local');
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')
            ->execute([$userId, $adminRoleId]);

        $auth = $this->makeAuthService($pdo);
        // Không throw → void. PHPUnit sẽ fail nếu có exception nào nổi lên.
        $auth->requireRoleByCode($userId, 'admin');
        $this->addToAssertionCount(1); // explicit: đã vào tới đây là PASS
    }

    /**
     * User chỉ có role 'staff' → thiếu 'admin' → ForbiddenException.
     */
    public function testRequireRoleByCodeForbidsStaffWhenAdminRequired(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('admin', 'Admin')");
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('staff', 'Staff')");
        $staffRoleId = (int) $pdo->query("SELECT id FROM roles WHERE code = 'staff'")->fetchColumn();

        $userId = $this->seedUser($pdo, 'staff@test.local');
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')
            ->execute([$userId, $staffRoleId]);

        $auth = $this->makeAuthService($pdo);
        $this->expectException(ForbiddenException::class);
        $auth->requireRoleByCode($userId, 'admin');
    }

    /**
     * User chỉ có role 'customer' → thiếu 'admin' → ForbiddenException.
     */
    public function testRequireRoleByCodeForbidsCustomerWhenAdminRequired(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('admin', 'Admin')");
        $customerId = (int) $pdo->query("SELECT id FROM roles WHERE code = 'customer'")->fetchColumn();

        $userId = $this->seedUser($pdo, 'customer@test.local');
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')
            ->execute([$userId, $customerId]);

        $auth = $this->makeAuthService($pdo);
        $this->expectException(ForbiddenException::class);
        $auth->requireRoleByCode($userId, 'admin');
    }

    /**
     * User có cả 'admin' và 'staff' → vẫn được phép (admin match).
     */
    public function testRequireRoleByCodeAllowsUserWithMultipleRolesIncludingAdmin(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('admin', 'Admin')");
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('staff', 'Staff')");
        $adminRoleId = (int) $pdo->query("SELECT id FROM roles WHERE code = 'admin'")->fetchColumn();
        $staffRoleId = (int) $pdo->query("SELECT id FROM roles WHERE code = 'staff'")->fetchColumn();

        $userId = $this->seedUser($pdo, 'superuser@test.local');
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')
            ->execute([$userId, $adminRoleId]);
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')
            ->execute([$userId, $staffRoleId]);

        $auth = $this->makeAuthService($pdo);
        $auth->requireRoleByCode($userId, 'admin');
        $this->addToAssertionCount(1);
    }

    /**
     * Role yêu cầu không tồn tại trong DB → ServiceUnavailableException
     * (fail-closed: không phải ForbiddenException).
     *
     * Ghi chú: API dùng ServiceUnavailableException cho lỗi cấu hình.
     * Phân biệt "admin chưa seed" (503) vs. "user thiếu quyền" (403).
     */
    public function testRequireRoleByCodeThrowsServiceUnavailableWhenRoleNotSeeded(): void
    {
        $pdo = $this->pdo(); // không seed 'admin'
        $userId = $this->seedUser($pdo, 'any@test.local');

        $auth = $this->makeAuthService($pdo);
        $this->expectException(ServiceUnavailableException::class);
        $auth->requireRoleByCode($userId, 'admin');
    }

    /**
     * Lỗi storage khi đọc bảng roles → ServiceUnavailableException,
     * KHÔNG biến thành ForbiddenException.
     *
     * Fault injection: DROP TABLE roles sau khi PDO object đã được tạo.
     */
    public function testRequireRoleByCodeWrapsRoleStorageErrorAsServiceUnavailable(): void
    {
        $pdo = $this->pdo();
        $userId = $this->seedUser($pdo, 'storagerole@test.local');

        // DROP roles sau khi PDO object tạo → findByCode() sẽ throw PDOException.
        $pdo->exec('DROP TABLE roles');

        $auth = $this->makeAuthService($pdo);
        $this->expectException(ServiceUnavailableException::class);
        $auth->requireRoleByCode($userId, 'admin');
    }

    /**
     * Lỗi storage khi đọc user_roles → ServiceUnavailableException,
     * KHÔNG biến thành ForbiddenException.
     *
     * Fault injection: seed role 'admin' OK, sau đó DROP user_roles.
     * findByCode() thành công, nhưng User::getRoles() throw PDOException.
     */
    public function testRequireRoleByCodeWrapsUserRolesStorageErrorAsServiceUnavailable(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO roles (code, name) VALUES ('admin', 'Admin')");
        $userId = $this->seedUser($pdo, 'storageuserroles@test.local');

        // DROP user_roles sau khi seed role → User::getRoles() fail.
        $pdo->exec('DROP TABLE user_roles');

        $auth = $this->makeAuthService($pdo);
        $this->expectException(ServiceUnavailableException::class);
        $auth->requireRoleByCode($userId, 'admin');
    }

    /**
     * roleCode rỗng ('') → findByCode('') → null → ServiceUnavailableException.
     *
     * "Danh sách role yêu cầu rỗng": API chỉ nhận 1 string. roleCode='' tương
     * đương gọi với code không tồn tại — fail-closed, không cấp quyền.
     */
    public function testRequireRoleByCodeTreatsEmptyCodeAsServiceUnavailable(): void
    {
        $pdo = $this->pdo();
        $userId = $this->seedUser($pdo, 'emptycode@test.local');

        $auth = $this->makeAuthService($pdo);
        $this->expectException(ServiceUnavailableException::class);
        $auth->requireRoleByCode($userId, '');
    }
}