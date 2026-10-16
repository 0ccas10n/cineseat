<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Database;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử App\Core\Model — helper prepared statement (mục 2 yêu cầu giai đoạn 2).
 * Test cô lập qua SQLite in-memory, không đụng MySQL thật.
 */
final class ModelTest extends TestCase
{
    public function testPreparedStatementHelpersWorkOnSqlite(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db = new Database(null, $pdo);

        $model = new FakeModel($db);
        $model->setupSqlite();

        // fetchAll
        $rows = $model->listAll();
        $this->assertCount(2, $rows);
        $this->assertSame('alice', $rows[0]['name']);

        // fetchOne với named param
        $row = $model->findById(2);
        $this->assertNotNull($row);
        $this->assertSame('bob', $row['name']);

        // findById không tồn tại → null
        $this->assertNull($model->findById(999));

        // execute + lastInsertId
        $newId = $model->insert('charlie');
        $this->assertNotSame('', $newId);
        $this->assertSame('charlie', $model->findById((int) $newId)['name']);
    }

    public function testPreparedStatementPreventsSqlInjection(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db = new Database(null, $pdo);

        $model = new FakeModel($db);
        $model->setupSqlite();

        // User input chứa SQL injection; prepared phải coi là literal.
        $evil = "x' OR '1'='1";
        $newId = $model->insert($evil);
        $row = $model->findById((int) $newId);
        $this->assertSame($evil, $row['name']);

        // Tổng row = 3 (2 seed + 1 injected literal), KHÔNG phải toàn bảng.
        $this->assertCount(3, $model->listAll());
    }
}
