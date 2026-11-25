<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;
use App\Core\SessionManager;
use App\Legacy\Models\Role;
use App\Legacy\Models\User;
use App\Legacy\Models\UserSession;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\AuthException;
use App\Services\Auth\AuthRequiredException;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\ForbiddenException;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\ValidationException;
use PDO;
use PDOException;

/**
 * AuthService — login/register/logout + role guard + current user lookup.
 *
 * Quy tắc Batch B:
 * - KHÔNG có controller, view, route, middleware, cookie set, redirect.
 *   Service trả array result / throw AuthException. Controller (Batch B+1)
 *   mới map sang HTTP.
 *
 * Login flow:
 *   1. Đọc cookie `cinema_session` raw secret. Null → lookup trả null →
 *      coi như "chưa có session" → tạo session mới sau khi verify OK.
 *   2. Hash secret → sidHash → SessionManager::lookup.
 *   3. Phân nhánh:
 *      - lookup trả row có user_id IS NULL + revoked_at NULL + idle OK →
 *        "guest hợp lệ". RotateSession (giữ id, đổi secret/hash, MSSQL
 *        build marker mới). Trả `['action' => 'rotated', 'sessionId' => id,
 *        'sidHash' => newSid, 'secret' => newSecret]`.
 *      - lookup trả row có user_id IS NOT NULL → "auth active". Throw
 *        `AlreadyAuthenticatedException`. KHÔNG đụng session, KHÔNG phát
 *        secret.
 *      - lookup trả null (revoked/expired/không tồn tại) → tạo session mới
 *        qua SessionManager::createSession. Trả `['action' => 'created',
 *        'sessionId' => id, 'sidHash' => newSid, 'secret' => newSecret]`.
 *   4. Credentials sai (email không tồn tại / password sai): throw
 *      `InvalidCredentialsException`. KHÔNG rotate, KHÔNG tạo, KHÔNG đổi
 *      CSRF/payload/expiry. Nếu email không tồn tại: đốt thời gian với
 *      `password_verify` + hash dummy.
 *   5. Lỗi storage (PDOException): bubble ServiceUnavailableException.
 *
 * Register flow:
 *   1. Validate email format + password >= 8 + full_name 1-150 + phone <= 20
 *      (phone optional).
 *   2. Email chuẩn hoá (lowercase + trim).
 *   3. Pre-check User::findByEmail — nếu có → EmailTakenException.
 *   4. password_hash cost 12. AuthService tự hash (model nhận hash).
 *   5. Transaction PDO:
 *      - INSERT user qua User::create.
 *      - SELECT role_id từ Role::findByCode('customer').
 *      - Nếu role null → rollback → throw ServiceUnavailableException
 *        ("role 'customer' chưa được seed").
 *      - INSERT user_roles.
 *      - COMMIT.
 *      Nếu bất kỳ step nào fail → rollback → bubble.
 *   6. KHÔNG auto-login. Trả `['userId' => int, 'redirect' => '/login']`.
 *
 * Logout flow:
 *   - Đọc cookie secret. Null → không có gì để revoke. Trả success.
 *   - lookup → null → success.
 *   - revokeSession(id). Trả `['sessionId' => id]`.
 *
 * Helpers:
 *   - `getCurrentUser($request)`: lookup session → nếu user_id → load user.
 *   - `requireAuth($request)`: throw AuthRequiredException nếu guest.
 *   - `requireRole($request, ...$roleIds)`: throw ForbiddenException nếu role
 *     không giao với required.
 */
final class AuthService
{
    /** Hash dummy để đốt thời gian khi email không tồn tại. */
    private string $dummyPasswordHash;

    public function __construct(
        private readonly Database $database,
        private readonly SessionManager $sessionManager,
        private readonly User $userModel,
        private readonly UserSession $userSessionModel,
        private readonly Role $roleModel
    ) {
        // Hash bcrypt cost 4 — test chạy nhanh. KHÔNG in ra log.
        $this->dummyPasswordHash = password_hash(
            str_repeat('x', 32),
            PASSWORD_BCRYPT,
            ['cost' => 4]
        );
    }

    // ---- Login --------------------------------------------------------------

    /**
     * @return array{
     *   action: 'rotated'|'created',
     *   sessionId: int,
     *   sidHash: string,
     *   secret: string,
     *   userId: int
     * }
     *
     * @throws AlreadyAuthenticatedException session auth active
     * @throws InvalidCredentialsException email không tồn tại hoặc password sai
     * @throws AccountLockedException status='locked'
     * @throws ValidationException input sai (email trống, password rỗng)
     * @throws ServiceUnavailableException lỗi storage
     */
    public function login(Request $request, string $email, string $password): array
    {
        $email = trim($email);
        $password = (string) $password;
        if ($email === '' || $password === '') {
            throw new ValidationException('email', 'Email và password là bắt buộc');
        }

        $normalized = User::normalizeEmail($email);

        // 1. Verify credentials TRƯỚC (không đụng session).
        $user = $this->userModel->findByEmail($normalized);
        if ($user === null) {
            // Đốt thời gian để chống timing attack lộ user existence.
            User::verifyPassword($password, $this->dummyPasswordHash);
            throw new InvalidCredentialsException();
        }
        $status = (string) ($user['status'] ?? '');
        if ($status !== 'active') {
            throw new AccountLockedException();
        }
        $userId = (int) $user['id'];
        $passwordHash = (string) $user['password_hash'];
        if (!User::verifyPassword($password, $passwordHash)) {
            throw new InvalidCredentialsException();
        }

        // 2. Verify OK. Giờ xử lý session.
        return $this->establishSessionForUser($request, $userId, $normalized);
    }

    /**
     * Tách logic session: lookup → phân nhánh → rotate/create.
     *
     * @return array{action: string, sessionId: int, sidHash: string, secret: string, userId: int}
     */
    private function establishSessionForUser(
        Request $request,
        int $userId,
        string $normalizedEmail
    ): array {
        $secret = $this->sessionManager->getSessionSecret($request);
        if ($secret === null || $secret === '') {
            // Không có cookie → tạo mới (kịch bản 4).
            return $this->createAuthSession($request, $userId);
        }

        $sidHash = hash('sha256', $secret);
        try {
            $row = $this->sessionManager->lookup($sidHash);
        } catch (PDOException $e) {
            throw new ServiceUnavailableException('Session storage error');
        }

        if ($row === null) {
            // Cookie không resolve (revoked/expired/không tồn tại) → kịch bản 4.
            return $this->createAuthSession($request, $userId);
        }

        $existingUserId = $row['user_id'] !== null ? (int) $row['user_id'] : null;
        if ($existingUserId !== null) {
            throw new AlreadyAuthenticatedException();
        }

        // Guest hợp lệ → rotate (giữ id, đổi secret/hash).
        // SessionManager::rotateSession tự build payload + marker mới.
        // KHÔNG fallback sang createSession khi rotate thất bại (runtime error
        // từ chối rotate ≠ lỗi storage → không fallback để tránh silent
        // change-of-behavior). Caller (controller/AuthMiddleware) xử lý
        // RuntimeException sau khi AuthService propagate.
        $existingSidHash = $this->sidHashFromRow($row);
        $sessionId = (int) $row['id'];
        $result = $this->sessionManager->rotateSession(
            $sessionId,
            $existingSidHash,
            $userId,
            '',  // SessionManager tự build payload
            $request
        );
        return [
            'action' => 'rotated',
            'sessionId' => $result['id'],
            'sidHash' => $result['sidHash'],
            'secret' => $result['secret'],
            'userId' => $userId,
        ];
    }

    /**
     * Tạo auth session mới (kịch bản 4). Marker mới do SessionManager build.
     *
     * @return array{action: string, sessionId: int, sidHash: string, secret: string, userId: int}
     */
    private function createAuthSession(Request $request, int $userId): array
    {
        try {
            $result = $this->sessionManager->createSession($userId, $request);
        } catch (PDOException $e) {
            throw new ServiceUnavailableException('Session creation failed');
        }
        return [
            'action' => 'created',
            'sessionId' => $result['id'],
            'sidHash' => $result['sidHash'],
            'secret' => $result['secret'],
            'userId' => $userId,
        ];
    }

    /**
     * Lấy sid_hash hex 64 từ row trả về từ UserSession::findByHash. Model
     * đã đảm bảo cột sid_hash được SELECT đúng format cho driver.
     */
    private function sidHashFromRow(array $row): string
    {
        $raw = (string) $row['sid_hash'];
        $driver = $this->database->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            return strtolower(bin2hex($raw));
        }
        return strtolower($raw);
    }

    // ---- Register -----------------------------------------------------------

    /**
     * @return array{userId: int, redirect: string}
     *
     * @throws ValidationException input sai
     * @throws EmailTakenException email trùng (cả pre-check lẫn INSERT)
     * @throws ServiceUnavailableException lỗi storage / role chưa seed
     */
    public function register(
        string $email,
        string $password,
        string $fullName,
        ?string $phone
    ): array {
        $emailTrimmed = trim($email);
        if ($emailTrimmed === ''
            || filter_var($emailTrimmed, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException('email', 'Email không hợp lệ');
        }
        if (strlen($password) < 8) {
            throw new ValidationException('password', 'Password tối thiểu 8 ký tự');
        }
        $fullNameTrimmed = trim($fullName);
        $fullLen = mb_strlen($fullNameTrimmed);
        if ($fullLen < 1 || $fullLen > 150) {
            throw new ValidationException('full_name', 'Họ tên phải 1-150 ký tự');
        }
        if ($phone !== null && strlen($phone) > 20) {
            throw new ValidationException('phone', 'Số điện thoại tối đa 20 ký tự');
        }

        $normalized = User::normalizeEmail($emailTrimmed);

        // Pre-check UX. Nếu match → throw trước (race-safe vì INSERT cũng
        // sẽ trigger UQ + wrap → cùng exception).
        if ($this->userModel->findByEmail($normalized) !== null) {
            throw new EmailTakenException();
        }

        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

        // Transaction: INSERT user + INSERT user_roles. Cùng PDO để đảm bảo
        // atomic trên MySQL (PDO mặc định là single connection).
        $pdo = $this->database->pdo();
        $inTransaction = false;
        try {
            $pdo->beginTransaction();
            $inTransaction = true;
            $userId = $this->userModel->create([
                'email' => $normalized,
                'password_hash' => $hash,
                'full_name' => $fullNameTrimmed,
                'phone' => $phone,
            ]);
            $roleRow = $this->roleModel->findByCode('customer');
            if ($roleRow === null) {
                throw new ServiceUnavailableException(
                    "role 'customer' not seeded"
                );
            }
            $roleId = (int) $roleRow['id'];
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            // driver-aware: MySQL có UTC_TIMESTAMP(6), SQLite dùng CURRENT_TIMESTAMP.
            $nowSql = $driver === 'mysql' ? 'UTC_TIMESTAMP(6)' : 'CURRENT_TIMESTAMP';
            $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, created_at)
                 VALUES (?, ?, {$nowSql})"
            )->execute([$userId, $roleId]);
            $pdo->commit();
            $inTransaction = false;
        } catch (\Throwable $e) {
            if ($inTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // EmailTakenException từ User::create (UQ) re-emit nguyên.
            // ServiceUnavailableException (role null) re-emit nguyên.
            // PDOException khác → wrap ServiceUnavailableException.
            if ($e instanceof AuthException) {
                throw $e;
            }
            if ($e instanceof PDOException) {
                throw new ServiceUnavailableException(
                    'Registration failed: storage error'
                );
            }
            throw $e;
        }

        return ['userId' => $userId, 'redirect' => '/login'];
    }

    // ---- Logout -------------------------------------------------------------

    /**
     * Revoke session hiện tại nếu có. KHÔNG throw khi không có session /
     * session đã revoke (idempotent).
     *
     * @return array{sessionId: int|null}
     */
    public function logout(Request $request): array
    {
        $secret = $this->sessionManager->getSessionSecret($request);
        if ($secret === null || $secret === '') {
            return ['sessionId' => null];
        }
        $sidHash = hash('sha256', $secret);
        try {
            $row = $this->sessionManager->lookup($sidHash);
        } catch (PDOException $e) {
            throw new ServiceUnavailableException('Session storage error');
        }
        if ($row === null) {
            return ['sessionId' => null];
        }
        $this->sessionManager->revokeSession((int) $row['id']);
        return ['sessionId' => (int) $row['id']];
    }

    // ---- Current user / role guard -----------------------------------------

    /**
     * Trả user hiện tại hoặc null nếu guest. Trả null khi session đã
     * revoke / expired (lookup null).
     *
     * @return array<string,mixed>|null
     */
    public function getCurrentUser(Request $request): ?array
    {
        $secret = $this->sessionManager->getSessionSecret($request);
        if ($secret === null || $secret === '') {
            return null;
        }
        $sidHash = hash('sha256', $secret);
        try {
            $row = $this->sessionManager->lookup($sidHash);
        } catch (PDOException $e) {
            throw new ServiceUnavailableException('Session storage error');
        }
        if ($row === null || $row['user_id'] === null) {
            return null;
        }
        $user = $this->userModel->findById((int) $row['user_id']);
        return $user;
    }

    /**
     * @return array<string,mixed> user row
     *
     * @throws AuthRequiredException session không có / guest
     */
    public function requireAuth(Request $request): array
    {
        $user = $this->getCurrentUser($request);
        if ($user === null) {
            throw new AuthRequiredException();
        }
        return $user;
    }

    /**
     * @param int ...$roleIds một hoặc nhiều role_id được phép
     *
     * @return array{user: array<string,mixed>, roles: list<int>}
     *
     * @throws AuthRequiredException session không có / guest
     * @throws ForbiddenException role không khớp
     */
    public function requireRole(Request $request, int ...$roleIds): array
    {
        $user = $this->requireAuth($request);
        $userId = (int) $user['id'];
        $userRoles = $this->userModel->getRoles($userId);
        if ($roleIds === []) {
            throw new ForbiddenException('No role required to match');
        }
        $intersection = array_intersect($roleIds, $userRoles);
        if ($intersection === []) {
            throw new ForbiddenException();
        }
        return ['user' => $user, 'roles' => $userRoles];
    }

    /**
     * Phân quyền theo MÃ role (vd 'admin') thay vì `role_id` cụ thể.
     *
     * Vì sao cần: `role_id` là AUTO_INCREMENT — hard-code id trong code/route
     * là rò rỉ coupling với thứ tự insert. `Role::findByCode()` tra theo mã
     * nghiệp vụ (`admin`/`staff`/`customer` — đã seed ở đợt 1).
     *
     * Fail-closed: role yêu cầu CHƯA được seed ⇒ `ServiceUnavailableException`
     * (503), KHÔNG coi như "user không có quyền" (403) — phân biệt được
     * "cấu hình sai" với "user sai quyền", và KHÔNG mở đường cho user
     * thường đi qua khi role admin bị thiếu.
     *
     * @param int    $userId   user đang xác thực
     * @param string $roleCode mã role nghiệp vụ
     *
     * @throws ForbiddenException         user không có role này
     * @throws ServiceUnavailableException role chưa seed / lỗi storage
     */
    public function requireRoleByCode(int $userId, string $roleCode): void
    {
        try {
            $role = $this->roleModel->findByCode($roleCode);
        } catch (PDOException $e) {
            throw new ServiceUnavailableException('Role lookup failed: storage error');
        }

        if ($role === null) {
            throw new ServiceUnavailableException(
                "role '{$roleCode}' not seeded"
            );
        }

        $roleId = (int) $role['id'];
        try {
            $userRoles = $this->userModel->getRoles($userId);
        } catch (PDOException $e) {
            throw new ServiceUnavailableException('Role lookup failed: storage error');
        }
        if (!in_array($roleId, $userRoles, true)) {
            throw new ForbiddenException();
        }
    }
}