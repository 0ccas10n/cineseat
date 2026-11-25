<?php

declare(strict_types=1);

namespace App\Tests\Unit\Models;

use App\Core\Database;
use App\Legacy\Models\User;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\ServiceUnavailableException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * User model — chạy trên SQLite in-memory. Integration test trên MySQL
 * sẽ kiểm chứng constraint UQ email + FK user_roles thực tế.
 */
final class UserModelTest extends TestCase
{
    private PDO $pdo;
    private User $model;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec(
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
        $this->pdo->exec(
            'CREATE TABLE user_roles (
                user_id INTEGER NOT NULL,
                role_id INTEGER NOT NULL,
                created_at TEXT NULL,
                PRIMARY KEY (user_id, role_id)
            )'
        );
        $db = new Database(config: null, pdoInject: $this->pdo);
        $this->model = new User($db);
    }

    private function makeHash(string $plain): string
    {
        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function testNormalizeEmailLowercasesAndTrims(): void
    {
        $this->assertSame('a@b.c', User::normalizeEmail('  A@B.C  '));
        $this->assertSame('', User::normalizeEmail(null));
        $this->assertSame('', User::normalizeEmail('   '));
    }

    public function testFindByEmailReturnsRowAndNormalizesLookup(): void
    {
        $hash = $this->makeHash('PlainTest?');
        $this->model->create([
            'email' => 'Mixed@Case.test',
            'password_hash' => $hash,
            'full_name' => 'Tester',
        ]);
        // Tra bằng uppercase + spaces — phải match (User::normalizeEmail).
        $row = $this->model->findByEmail('  MIXED@case.TEST  ');
        $this->assertNotNull($row);
        $this->assertSame('mixed@case.test', (string) $row['email']);
        $this->assertSame('Tester', (string) $row['full_name']);
    }

    public function testFindByEmailReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->model->findByEmail('nobody@nowhere.test'));
    }

    public function testFindByEmailReturnsNullForEmptyInput(): void
    {
        $this->assertNull($this->model->findByEmail(''));
        $this->assertNull($this->model->findByEmail('   '));
    }

    public function testCreateInsertsRowWithProvidedPasswordHash(): void
    {
        // Caller (AuthService) hash trước khi gọi. Model NHẬN hash, KHÔNG tự hash.
        $providedHash = $this->makeHash('MyPlain?');
        $id = $this->model->create([
            'email' => 'plain@test.local',
            'password_hash' => $providedHash,
            'full_name' => 'Plain User',
            'phone' => '0901234567',
        ]);
        $this->assertGreaterThan(0, $id);

        // SELECT round-trip bằng raw PDO — verify hash được lưu nguyên vẹn.
        $row = $this->pdo->query("SELECT * FROM users WHERE id = {$id}")
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('plain@test.local', (string) $row['email']);
        $this->assertSame($providedHash, (string) $row['password_hash'],
            'password_hash phải được lưu nguyên, KHÔNG qua hash lần 2');
        $this->assertSame('Plain User', (string) $row['full_name']);
        $this->assertSame('0901234567', (string) $row['phone']);
        // verifyPassword round-trip phải pass (sanity check format đúng bcrypt).
        $this->assertTrue(
            User::verifyPassword('MyPlain?', (string) $row['password_hash']),
            'password_verify với plain gốc phải pass'
        );
    }

    public function testCreateNormalizesEmailBeforeInsert(): void
    {
        $id = $this->model->create([
            'email' => '  UPPER@Case.local  ',
            'password_hash' => $this->makeHash('Plain?'),
            'full_name' => 'U',
        ]);
        $row = $this->pdo->query("SELECT email FROM users WHERE id = {$id}")
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('upper@case.local', (string) $row['email']);
    }

    public function testCreateRaisesEmailTakenOnDuplicateUQLikeFailure(): void
    {
        // SQLite: UQ failed → PDOException SQLSTATE 23000 + driver 19 +
        // message chứa 'uq_users_email'.
        $this->model->create([
            'email' => 'dup@test.local',
            'password_hash' => $this->makeHash('Plain?'),
            'full_name' => 'First',
        ]);
        $this->expectException(EmailTakenException::class);
        $this->model->create([
            'email' => 'DUP@Test.local',
            'password_hash' => $this->makeHash('Other?'),
            'full_name' => 'Second',
        ]);
    }

    public function testCreateWrapsOtherPdoErrorsAsServiceUnavailable(): void
    {
        // FK failure mô phỏng bằng cách drop bảng users, insert sẽ fail
        // với "no such table" — KHÔNG phải UQ → wrap thành ServiceUnavailable.
        $this->pdo->exec('DROP TABLE users');
        $this->expectException(ServiceUnavailableException::class);
        $this->model->create([
            'email' => 'x@test.local',
            'password_hash' => $this->makeHash('Plain?'),
            'full_name' => 'X',
        ]);
    }

    public function testVerifyPasswordAcceptsCorrectPlain(): void
    {
        $hash = $this->makeHash('Correct?');
        $this->assertTrue(User::verifyPassword('Correct?', $hash));
    }

    public function testVerifyPasswordRejectsIncorrectPlain(): void
    {
        $hash = $this->makeHash('Correct?');
        $this->assertFalse(User::verifyPassword('Wrong?', $hash));
    }

    public function testGetRolesReturnsRoleIdsAscending(): void
    {
        $id = $this->model->create([
            'email' => 'roles@test.local',
            'password_hash' => $this->makeHash('Plain?'),
            'full_name' => 'R',
        ]);
        $this->pdo->exec("INSERT INTO user_roles (user_id, role_id) VALUES ({$id}, 7)");
        $this->pdo->exec("INSERT INTO user_roles (user_id, role_id) VALUES ({$id}, 3)");
        $this->pdo->exec("INSERT INTO user_roles (user_id, role_id) VALUES ({$id}, 1)");
        $this->assertSame([1, 3, 7], $this->model->getRoles($id));
    }

    public function testGetRolesReturnsEmptyArrayForUserWithoutRoles(): void
    {
        $id = $this->model->create([
            'email' => 'noroles@test.local',
            'password_hash' => $this->makeHash('Plain?'),
            'full_name' => 'N',
        ]);
        $this->assertSame([], $this->model->getRoles($id));
    }
}
