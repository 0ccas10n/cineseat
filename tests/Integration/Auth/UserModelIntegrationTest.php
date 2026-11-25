<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Core\Database;
use App\Legacy\Models\User;
use App\Services\Auth\EmailTakenException;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * User model trên MySQL `cinema_booking_test`. Verify:
 * - create round-trip với email chuẩn hoá.
 * - UQ `uq_users_email` thực sự chặn INSERT trùng (PDOException 23000 +
 *   driver 1062 + tên index chứa `uq_users_email`).
 * - verifyPassword pass với hash bcrypt cost 12.
 *
 * Cleanup đúng ID qua AuthFixtureTrait::cleanupTracked.
 */
final class UserModelIntegrationTest extends TestCase
{
    use AuthFixtureTrait;

    private User $user;

    protected function setUp(): void
    {
        $this->initAuthPdo();
        $this->user = new User(new Database(config: null, pdoInject: $this->authPdo));
    }

    protected function tearDown(): void
    {
        // cleanupUser: xóa user_roles → users theo FK order, theo tracked id.
        foreach ($this->authUserIds as $uid) {
            $this->authPdo()->prepare('DELETE FROM user_roles WHERE user_id = ?')
                ->execute([$uid]);
            $this->authPdo()->prepare('DELETE FROM users WHERE id = ?')
                ->execute([$uid]);
        }
        $this->authUserIds = [];
    }

    public function testCreateAndFindByEmailRoundTripOnMySql(): void
    {
        $plain = 'MyPlain?';
        $hash = password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]);
        $email = 'user-' . bin2hex(random_bytes(4)) . '@test.local';
        $id = $this->user->create([
            'email' => $email,
            'password_hash' => $hash,
            'full_name' => 'Round Trip',
            'phone' => '0900000000',
        ]);
        $this->trackUserId($id);
        $this->assertGreaterThan(0, $id);

        // SELECT round-trip qua findByEmail với email chuẩn hoá khác case.
        $row = $this->user->findByEmail(strtoupper($email));
        $this->assertNotNull($row);
        $this->assertSame($id, (int) $row['id']);
        $this->assertSame($email, (string) $row['email'],
            'email phải được lưu đã chuẩn hoá (lowercase)');
        $this->assertSame('Round Trip', (string) $row['full_name']);
        $this->assertSame($hash, (string) $row['password_hash'],
            'password_hash lưu nguyên qua INSERT');
        $this->assertTrue(User::verifyPassword($plain, (string) $row['password_hash']),
            'password_verify round-trip phải pass (bcrypt cost 12)');
    }

    public function testUniqueEmailConstraintBlocksDuplicateAtInsert(): void
    {
        // Test UQ thực sự chặn: pre-check `findByEmail` TRẢ NULL trước,
        // nhưng INSERT thứ 2 (không qua model pre-check) phải trigger UQ.
        // Thực hiện bằng raw PDO INSERT để thật sự test constraint DB.
        $email = 'uq-' . bin2hex(random_bytes(4)) . '@test.local';

        // Insert lần 1 qua model (pre-check pass, INSERT OK).
        $id1 = $this->user->create([
            'email' => $email,
            'password_hash' => password_hash('First?', PASSWORD_BCRYPT, ['cost' => 4]),
            'full_name' => 'First',
        ]);
        $this->trackUserId($id1);

        // Pre-check phải thấy row.
        $this->assertNotNull($this->user->findByEmail($email));

        // Insert lần 2 qua raw PDO (bypass pre-check của model) với email
        // khác case — UQ trên cột `email` chuẩn hoá nên vẫn dính.
        $stmt = $this->authPdo()->prepare(
            'INSERT INTO users (email, password_hash, full_name, status,
                                created_at, updated_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $threw = false;
        $errorInfo = null;
        try {
            $stmt->execute([
                strtoupper($email),  // case khác để verify UQ normalized
                password_hash('Second?', PASSWORD_BCRYPT, ['cost' => 4]),
                'Second',
                'active',
            ]);
        } catch (\PDOException $e) {
            $threw = true;
            $errorInfo = $e->errorInfo;
        }
        $this->assertTrue($threw, 'INSERT trùng UQ phải ném PDOException');
        $this->assertNotNull($errorInfo);
        $this->assertSame('23000', (string) $errorInfo[0],
            'SQLSTATE phải là 23000 (integrity constraint)');
        $this->assertSame(1062, (int) $errorInfo[1],
            'MySQL driver code phải là 1062 (Duplicate entry)');
        $this->assertStringContainsString('uq_users_email',
            strtolower((string) $errorInfo[2]),
            'Message phải chứa tên UQ uq_users_email');
    }

    public function testGetRoleCodesReturnsSortedCodes(): void
    {
        // F1b: guard tra permission theo MÃ role, nhiều role trả theo code ASC.
        $userId = $this->seedUserFixture('roles-' . bin2hex(random_bytes(4)) . '@test.local', roleCode: 'staff');
        $this->trackUserId($userId);
        $this->authPdo()->prepare(
            'INSERT INTO user_roles (user_id, role_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))'
        )->execute([$userId, $this->getRoleId('admin')]);

        $this->assertSame(['admin', 'staff'], $this->user->getRoleCodes($userId));
    }

    public function testGetRoleCodesEmptyForUserWithoutRoles(): void
    {
        $userId = $this->seedUserFixture('noroles-' . bin2hex(random_bytes(4)) . '@test.local');
        $this->trackUserId($userId);
        $this->authPdo()->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$userId]);

        $this->assertSame([], $this->user->getRoleCodes($userId));
    }

    public function testCreateRaisesEmailTakenOnDuplicateInsertViaModel(): void
    {
        // Model tự wrap PDOException UQ → EmailTakenException.
        $email = 'dup-' . bin2hex(random_bytes(4)) . '@test.local';
        $id1 = $this->user->create([
            'email' => $email,
            'password_hash' => password_hash('First?', PASSWORD_BCRYPT, ['cost' => 4]),
            'full_name' => 'F',
        ]);
        $this->trackUserId($id1);

        // Gọi create lần 2 với cùng email (qua model): pre-check sẽ thấy
        // row → phải throw EmailTakenException.
        $this->expectException(EmailTakenException::class);
        $this->user->create([
            'email' => $email,
            'password_hash' => password_hash('Second?', PASSWORD_BCRYPT, ['cost' => 4]),
            'full_name' => 'S',
        ]);
    }
}