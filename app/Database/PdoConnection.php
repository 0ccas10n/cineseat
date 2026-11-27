<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Database;
use PDO;

/**
 * Cầu nối tạm (P7, Q-P7-7): connection Laravel cho code còn sở hữu PDO của `App\Core\Database`.
 *
 * shortcut: `borrow()` xóa khi PaymentService chuyển sang Laravel (P8); `reconnecting()` xóa khi
 * `bin/expire-*.php` thành lệnh artisan (P10).
 */
final class PdoConnection
{
    /**
     * Mượn đúng PDO đang mở transaction của code cũ. Không có reconnector: mất kết nối thì ném, không
     * chạy lại câu ghi trên PDO khác (Laravel tự chạy lại khi bộ đếm transaction của nó bằng 0).
     */
    public static function borrow(PDO $pdo): UtcMySqlConnection
    {
        return new UtcMySqlConnection($pdo, '', '', ['driver' => 'mysql', 'name' => 'legacy-pdo']);
    }

    /**
     * Connection riêng của tiến trình CLI: mở lười, và nối lại được sau khi service bỏ connection vì
     * commit/rollback hỏng, để suất kế tiếp vẫn chạy.
     *
     * @param array<string,mixed> $config nội dung config/cinema/database.php
     */
    public static function reconnecting(array $config): UtcMySqlConnection
    {
        $open = static fn (): PDO => (new Database($config))->pdo();
        $connection = new UtcMySqlConnection($open, '', '', ['driver' => 'mysql', 'name' => 'cli']);
        $connection->setReconnector(static function (UtcMySqlConnection $connection) use ($open): void {
            $connection->setPdo($open());
        });

        return $connection;
    }
}
