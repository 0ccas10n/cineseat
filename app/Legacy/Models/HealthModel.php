<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;
use PDO;
use PDOException;

/**
 * HealthModel — chỉ chạy SELECT NOW() (MySQL) hoặc tương đương SQLite
 * để xác minh kết nối DB hoạt động.
 *
 * Theo yêu cầu giai đoạn 2, mục 3:
 * - Controller và View KHÔNG truy vấn DB trực tiếp; chỉ Model mới truy vấn.
 * - Khi DB thất bại, ném PDOException; Controller bắt → trả HTTP 503 với
 *   thông báo tối thiểu. KHÔNG lộ DSN/password/stack trace.
 *
 * Tương thích MySQL + SQLite: detect driver qua PDO::ATTR_DRIVER_NAME.
 * (Chỉ phục vụ test cô lập với SQLite in-memory; production dùng MySQL.)
 */
final class HealthModel extends Model
{
    /**
     * Chạy SELECT NOW() (hoặc datetime('now') cho SQLite) và trả về kết quả.
     *
     * @return array{now: string}
     * @throws PDOException Khi kết nối hoặc truy vấn thất bại.
     */
    public function now(): array
    {
        $pdo = $this->pdo();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "SELECT datetime('now') AS `now`"
            : 'SELECT NOW() AS `now`';

        $row = $this->fetchOne($sql);
        if ($row === null || !isset($row['now'])) {
            throw new PDOException('SELECT NOW() returned no rows');
        }
        return ['now' => (string) $row['now']];
    }
}
