<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Model — base class cho model, cung cấp kết nối PDO + helper prepared statement.
 *
 * Quy tắc (theo yêu cầu giai đoạn 2, mục 2):
 * - Mọi truy vấn đều qua prepared statement (PDO::prepare) — chống SQL injection.
 * - Helper `query(string $sql, array $params = [])` chạy truy vấn có tham số
 *   và trả PDOStatement.
 * - Helper `fetchOne/fetchAll` gọn cho SELECT.
 * - Helper `execute` cho INSERT/UPDATE/DELETE, trả affected row count.
 * - KHÔNG in DSN, password, stack trace ra response công khai. Lỗi PDO ném
 *   PDOException cho controller; controller mới quyết định HTTP 503.
 * - Cho phép inject Database qua constructor để test (test cô lập, không
 *   dừng/xóa DB thật).
 */
abstract class Model
{
    public function __construct(protected Database $database)
    {
    }

    public function database(): Database
    {
        return $this->database;
    }

    /**
     * Lấy PDO (lazy). Ném PDOException nếu kết nối thất bại.
     */
    protected function pdo(): PDO
    {
        return $this->database->pdo();
    }

    /**
     * Prepared statement helper. Trả PDOStatement đã execute.
     *
     * @param string                $sql    Câu SQL có placeholder (? hoặc :name).
     * @param array<int|string,mixed> $params Tham số theo vị trí hoặc tên.
     */
    protected function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * @param array<int|string,mixed> $params
     * @return array<string,mixed>|null
     */
    protected function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @param array<int|string,mixed> $params
     * @return list<array<string,mixed>>
     */
    protected function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->query($sql, $params)->fetchAll();
        return $rows;
    }

    /**
     * Chạy INSERT/UPDATE/DELETE.
     *
     * @param array<int|string,mixed> $params
     * @return int Số dòng bị ảnh hưởng.
     */
    protected function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Trả về ID vừa insert (auto-increment).
     */
    protected function lastInsertId(): string
    {
        return $this->pdo()->lastInsertId();
    }
}
