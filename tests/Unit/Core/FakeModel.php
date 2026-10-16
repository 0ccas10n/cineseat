<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Database;
use App\Core\Model;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Subclass Model để test helper prepared statement với SQLite in-memory.
 * Test cô lập, không đụng MySQL thật.
 */
final class FakeModel extends Model
{
    public function setupSqlite(): void
    {
        $this->execute('CREATE TABLE demo (id INTEGER PRIMARY KEY, name TEXT)');
        $this->execute("INSERT INTO demo (name) VALUES ('alice'), ('bob')");
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return $this->fetchAll('SELECT id, name FROM demo ORDER BY id');
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->fetchOne('SELECT id, name FROM demo WHERE id = :id', ['id' => $id]);
    }

    public function insert(string $name): string
    {
        $this->execute('INSERT INTO demo (name) VALUES (:name)', ['name' => $name]);
        return $this->lastInsertId();
    }
}
