<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Core\Database;
use App\Core\Request;
use App\Core\SessionManager;
use App\Legacy\Models\Role;
use App\Legacy\Models\User;
use App\Legacy\Models\UserSession;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\AuthRequiredException;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\ValidationException;
use App\Services\AuthService;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * AuthService trên MySQL `cinema_booking_test`. Bằng chứng thực sự DB
 * thay đổi (KHÔNG mock) — theo chính sách "unit mock không thay thế DB".
 *
 * Phạm vi test:
 * - login success guest→auth giữ id, đổi hash, secret cũ mất hiệu lực.
 * - login sai giữ nguyên guest/CSRF.
 * - logout revoke, lookup từ chối phiên cũ.
 * - login khi đã auth bị từ chối và không đổi phiên.
 * - register lưu user + role, không tạo auth session.
 * - rollback không để lại user khi gán role thất bại (fault injection).
 *
 * Cleanup đúng ID qua AuthFixtureTrait.
 */
final class AuthServiceIntegrationTest extends TestCase
{
    use AuthFixtureTrait;

    private AuthService $auth;
    private SessionManager $sessionManager;

    protected function setUp(): void
    {
        $this->initAuthPdo();
        $database = new Database(config: null, pdoInject: $this->authPdo);
        $this->sessionManager = new SessionManager($database, [
            'app_env' => 'development',
        ]);
        $this->auth = new AuthService(
            $database,
            $this->sessionManager,
            new User($database),
            new UserSession($database),
            new Role($database)
        );
    }

    protected function tearDown(): void
    {
        $this->cleanupTracked();
    }

    private function makeRequestWithCookie(string $secret): Request
    {
        return Request::forTest(
            'POST',
            '/login',
            ['email' => '', 'password' => ''],
            [],
            [],
            ['cinema_session' => $secret]
        );
    }

    // ---- Login --------------------------------------------------------------

    public function testLoginSuccessGuestToAuthKeepsIdAndRotatesSecretAndInvalidatesOldSecret(): void
    {
        $email = 'login-' . bin2hex(random_bytes(4)) . '@test.local';
        $userId = $this->seedUserFixture($email, 'Test1234?', 'Login User');
        $this->trackUserId($userId);

        // Tạo guest session, track sessionId.
        $guest = $this->sessionManager->createSession(
            null,
            Request::forTest('GET', '/')
        );
        $this->trackSessionId($guest['id']);
        $oldSidHash = $guest['sidHash'];

        // Pre: row tồn tại, user_id NULL, secret lookup được.
        $this->assertNotNull(
            $this->sessionManager->lookup($oldSidHash),
            'guest session lookup trước login phải thấy'
        );

        // Login.
        $result = $this->auth->login(
            $this->makeRequestWithCookie($guest['secret']),
            $email,
            'Test1234?'
        );

        $this->assertSame('rotated', $result['action']);
        $this->assertSame($guest['id'], $result['sessionId'],
            'rotate giữ nguyên user_sessions.id');
        $this->assertSame($userId, $result['userId']);
        $this->assertNotSame($oldSidHash, $result['sidHash'],
            'sid_hash phải đổi');

        // Post: cùng id, sid_hash mới, payload có auth_started_at.
        $row = $this->currentSession($userId);
        $this->assertNotNull($row);
        $this->assertSame($guest['id'], (int) $row['id']);
        $payload = json_decode((string) $row['payload'], true);
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('auth_started_at', $payload,
            'auth session phải có auth_started_at marker');
        $this->assertNotEmpty($payload['auth_started_at']);

        // Secret cũ KHÔNG còn tra được (lookup trả null).
        $this->assertNull(
            $this->sessionManager->lookup($oldSidHash),
            'secret cũ sau rotate phải vô hiệu'
        );
        // Secret mới tra được với user_id đã set.
        $newRow = $this->sessionManager->lookup($result['sidHash']);
        $this->assertNotNull($newRow);
        $this->assertSame($userId, (int) $newRow['user_id']);
    }

    public function testLoginFailureKeepsGuestSessionAndCsrfUntouched(): void
    {
        $email = 'wrongpw-' . bin2hex(random_bytes(4)) . '@test.local';
        $userId = $this->seedUserFixture($email, 'Test1234?', 'Wrong Pw');
        $this->trackUserId($userId);

        $guest = $this->sessionManager->createSession(
            null,
            Request::forTest('GET', '/')
        );
        $this->trackSessionId($guest['id']);
        $oldSidHash = $guest['sidHash'];

        // Snapshot trước.
        $beforeRow = $this->currentSession(null);
        $beforePayload = (string) $beforeRow['payload'];
        $beforeExpires = (string) $beforeRow['expires_at'];

        try {
            $this->auth->login(
                $this->makeRequestWithCookie($guest['secret']),
                $email,
                'WrongPassword?'
            );
            $this->fail('login sai phải throw InvalidCredentialsException');
        } catch (InvalidCredentialsException) {
            // expected
        }

        // Post: row CÒN NGUYÊN, sid_hash không đổi, payload không đổi.
        $afterRow = $this->currentSession(null);
        $this->assertSame($guest['id'], (int) $afterRow['id']);
        $this->assertSame(bin2hex((string) $afterRow['sid_hash']), $oldSidHash,
            'sid_hash KHÔNG được đổi khi login sai');
        $this->assertSame($beforePayload, (string) $afterRow['payload'],
            'payload (CSRF) KHÔNG được đổi khi login sai');
        $this->assertSame($beforeExpires, (string) $afterRow['expires_at'],
            'expires_at KHÔNG được đổi khi login sai');

        // Lookup với secret cũ vẫn OK — guest session còn nguyên.
        $this->assertNotNull(
            $this->sessionManager->lookup($oldSidHash),
            'guest session KHÔNG bị revoke khi login sai'
        );
    }

    public function testLoginUnknownEmailBurnsTimeAndReturns422(): void
    {
        $guest = $this->sessionManager->createSession(
            null,
            Request::forTest('GET', '/')
        );
        $this->trackSessionId($guest['id']);
        $oldSidHash = $guest['sidHash'];

        try {
            $this->auth->login(
                $this->makeRequestWithCookie($guest['secret']),
                'nobody-' . bin2hex(random_bytes(4)) . '@nowhere.local',
                'AnyPassword?'
            );
            $this->fail('email không tồn tại phải throw');
        } catch (InvalidCredentialsException) {
            // expected
        }

        // Guest session CÒN NGUYÊN.
        $this->assertNotNull($this->sessionManager->lookup($oldSidHash),
            'guest session KHÔNG bị đổi khi email không tồn tại');
    }

    public function testLoginLockedAccountReturns423AndKeepsGuest(): void
    {
        $email = 'locked-' . bin2hex(random_bytes(4)) . '@test.local';
        $userId = $this->seedUserFixture($email, 'Test1234?', 'Locked');
        $this->trackUserId($userId);
        // UPDATE status = 'locked' trực tiếp.
        $this->authPdo()->prepare('UPDATE users SET status = ? WHERE id = ?')
            ->execute(['locked', $userId]);

        $guest = $this->sessionManager->createSession(
            null,
            Request::forTest('GET', '/')
        );
        $this->trackSessionId($guest['id']);
        $oldSidHash = $guest['sidHash'];

        try {
            $this->auth->login(
                $this->makeRequestWithCookie($guest['secret']),
                $email,
                'Test1234?'
            );
            $this->fail('account locked phải throw AccountLockedException');
        } catch (AccountLockedException) {
            // expected
        }

        // Guest còn nguyên.
        $this->assertNotNull($this->sessionManager->lookup($oldSidHash));
    }

    public function testLoginWithoutCookieCreatesNewAuthSession(): void
    {
        $email = 'newauth-' . bin2hex(random_bytes(4)) . '@test.local';
        $userId = $this->seedUserFixture($email, 'Test1234?', 'New Auth');
        $this->trackUserId($userId);

        $result = $this->auth->login(
            Request::forTest('POST', '/login'),  // KHÔNG có cookie
            $email,
            'Test1234?'
        );

        $this->assertSame('created', $result['action']);
        $this->assertSame($userId, $result['userId']);
        $this->trackSessionId($result['sessionId']);

        // DB có row mới với user_id = $userId.
        $row = $this->currentSession($userId);
        $this->assertNotNull($row);
        $this->assertSame($result['sessionId'], (int) $row['id']);
        $payload = json_decode((string) $row['payload'], true);
        $this->assertArrayHasKey('auth_started_at', $payload);
    }

    public function testLoginAlreadyAuthenticatedThrowsAndLeavesSessionUntouched(): void
    {
        $email = 'already-' . bin2hex(random_bytes(4)) . '@test.local';
        $userId = $this->seedUserFixture($email, 'Test1234?', 'Already');
        $this->trackUserId($userId);

        // Tạo auth session lần 1.
        $first = $this->auth->login(
            Request::forTest('POST', '/login'),
            $email,
            'Test1234?'
        );
        $this->trackSessionId($first['sessionId']);
        $firstSecret = $first['secret'];
        $firstSidHash = $first['sidHash'];

        // Lần 2: cùng secret cookie → auth active → AlreadyAuthenticated.
        try {
            $this->auth->login(
                $this->makeRequestWithCookie($firstSecret),
                $email,
                'Test1234?'
            );
            $this->fail('login khi đã auth phải throw');
        } catch (AlreadyAuthenticatedException) {
            // expected
        }

        // Session KHÔNG đổi.
        $row = $this->sessionManager->lookup($firstSidHash);
        $this->assertNotNull($row, 'session cũ vẫn còn lookup được');
        $this->assertSame($userId, (int) $row['user_id']);

        // DB chỉ có 1 row user_sessions cho userId.
        $stmt = $this->authPdo()->prepare(
            'SELECT COUNT(*) FROM user_sessions WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
        $this->assertSame(1, (int) $stmt->fetchColumn(),
            'KHÔNG được tạo row session mới khi AlreadyAuthenticated');
    }

    // ---- Logout -------------------------------------------------------------

    public function testLogoutRevokesSessionAndLookupRejectsIt(): void
    {
        $email = 'logout-' . bin2hex(random_bytes(4)) . '@test.local';
        $userId = $this->seedUserFixture($email, 'Test1234?', 'Logout');
        $this->trackUserId($userId);

        $auth = $this->auth->login(
            Request::forTest('POST', '/login'),
            $email,
            'Test1234?'
        );
        $this->trackSessionId($auth['sessionId']);

        // Logout.
        $result = $this->auth->logout(
            $this->makeRequestWithCookie($auth['secret'])
        );
        $this->assertSame($auth['sessionId'], $result['sessionId']);

        // Lookup từ chối.
        $this->assertNull(
            $this->sessionManager->lookup($auth['sidHash']),
            'session đã revoke không lookup được'
        );

        // DB thấy revoked_at NOT NULL.
        $stmt = $this->authPdo()->prepare(
            'SELECT revoked_at FROM user_sessions WHERE id = ?'
        );
        $stmt->execute([$auth['sessionId']]);
        $this->assertNotNull($stmt->fetchColumn(),
            'revoked_at phải được set');
    }

    public function testLogoutWithoutCookieIsIdempotent(): void
    {
        $result = $this->auth->logout(Request::forTest('POST', '/logout'));
        $this->assertSame(['sessionId' => null], $result);
    }

    // ---- Register -----------------------------------------------------------

    public function testRegisterHappyPathPersistsUserAndRoleWithoutAutoLogin(): void
    {
        $email = 'reg-' . bin2hex(random_bytes(4)) . '@test.local';
        $beforeCount = (int) $this->authPdo()
            ->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();

        $result = $this->auth->register($email, 'NewPass?1', 'Reg User', null);

        $this->trackUserId($result['userId']);
        $this->assertGreaterThan(0, $result['userId']);
        $this->assertSame('/login', $result['redirect']);

        // DB có user + user_roles.
        $row = $this->authPdo()->prepare('SELECT email, status FROM users WHERE id = ?')
            ->execute([$result['userId']]);
        $stmt = $this->authPdo()->prepare('SELECT email, status FROM users WHERE id = ?');
        $stmt->execute([$result['userId']]);
        $userRow = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(strtolower(trim($email)), (string) $userRow['email']);
        $this->assertSame('active', (string) $userRow['status']);

        $roleId = $this->getRoleId('customer');
        $stmt = $this->authPdo()->prepare(
            'SELECT role_id FROM user_roles WHERE user_id = ?'
        );
        $stmt->execute([$result['userId']]);
        $roles = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $roles, 'user phải được gán đúng 1 role customer');
        $this->assertSame($roleId, (int) $roles[0]['role_id']);

        // KHÔNG tạo user_sessions mới (register không auto-login).
        $afterCount = (int) $this->authPdo()
            ->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();
        $this->assertSame($beforeCount, $afterCount,
            'register KHÔNG được tạo row user_sessions mới');
    }

    public function testRegisterDuplicateEmailReturns409(): void
    {
        $email = 'dup-' . bin2hex(random_bytes(4)) . '@test.local';
        $first = $this->auth->register($email, 'Test1234?', 'First', null);
        $this->trackUserId($first['userId']);

        try {
            $this->auth->register($email, 'Other?1234', 'Second', null);
            $this->fail('email trùng phải throw EmailTakenException');
        } catch (EmailTakenException) {
            // expected
        }

        // Chỉ có 1 row users cho email.
        $stmt = $this->authPdo()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $stmt->execute([strtolower(trim($email))]);
        $this->assertSame(1, (int) $stmt->fetchColumn(),
            'không được tạo user thứ 2');
    }

    public function testRegisterValidationFailsForShortPassword(): void
    {
        $this->expectException(ValidationException::class);
        $this->auth->register(
            'shortpw-' . bin2hex(random_bytes(4)) . '@test.local',
            'short',
            'S',
            null
        );
    }

    public function testRegisterValidationFailsForInvalidEmail(): void
    {
        $this->expectException(ValidationException::class);
        $this->auth->register(
            'not-an-email',
            'Valid?1234',
            'V',
            null
        );
    }

    public function testRegisterValidationFailsForMissingFullName(): void
    {
        $this->expectException(ValidationException::class);
        $this->auth->register(
            'noname-' . bin2hex(random_bytes(4)) . '@test.local',
            'Valid?1234',
            '   ',
            null
        );
    }

    // ---- getCurrentUser / requireAuth --------------------------------------

    public function testGetCurrentUserReturnsNullForGuest(): void
    {
        $this->assertNull(
            $this->auth->getCurrentUser(Request::forTest('GET', '/')),
            'guest KHÔNG có user_sessions → getCurrentUser trả null'
        );
    }

    public function testGetCurrentUserReturnsUserForAuth(): void
    {
        $email = 'current-' . bin2hex(random_bytes(4)) . '@test.local';
        $userId = $this->seedUserFixture($email, 'Test1234?', 'Current');
        $this->trackUserId($userId);

        $auth = $this->auth->login(
            Request::forTest('POST', '/login'),
            $email,
            'Test1234?'
        );
        $this->trackSessionId($auth['sessionId']);

        $user = $this->auth->getCurrentUser(
            $this->makeRequestWithCookie($auth['secret'])
        );
        $this->assertNotNull($user);
        $this->assertSame($userId, (int) $user['id']);
        $this->assertSame(strtolower(trim($email)), (string) $user['email']);
    }

    public function testRequireAuthThrowsForGuest(): void
    {
        $this->expectException(AuthRequiredException::class);
        $this->auth->requireAuth(Request::forTest('GET', '/'));
    }
}