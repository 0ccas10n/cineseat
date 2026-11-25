<?php

declare(strict_types=1);

namespace App\Tests\Unit\Models;

use App\Core\Database;
use App\Legacy\Models\Role;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * Role — chạy SQLite in-memory. Không có logic phức tạp; test vừa đủ.
 */
final class RoleModelTest extends TestCase
{
    private PDO $pdo;
    private Role $model;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec(
            'CREATE TABLE roles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code VARCHAR(32) NOT NULL UNIQUE,
                name VARCHAR(100) NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )'
        );
        $this->pdo->exec(
            "INSERT INTO roles (code, name) VALUES ('customer', 'Khách hàng')"
        );
        $this->pdo->exec(
            "INSERT INTO roles (code, name) VALUES ('staff', 'Nhân viên')"
        );
        $db = new Database(config: null, pdoInject: $this->pdo);
        $this->model = new Role($db);
    }

    public function testFindByCodeReturnsRow(): void
    {
        $row = $this->model->findByCode('customer');
        $this->assertNotNull($row);
        $this->assertSame('customer', (string) $row['code']);
        $this->assertSame('Khách hàng', (string) $row['name']);
    }

    public function testFindByCodeReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->model->findByCode('admin'));
        $this->assertNull($this->model->findByCode(''));
    }

    public function testGetAllReturnsRolesOrderedByCode(): void
    {
        $rows = $this->model->getAll();
        $codes = array_map(static fn (array $r): string => (string) $r['code'], $rows);
        $this->assertSame(['customer', 'staff'], $codes);
    }

    public function testGetAllReturnsEmptyArrayWhenNoRoles(): void
    {
        $this->pdo->exec('DELETE FROM roles');
        $this->assertSame([], $this->model->getAll());
    }
}