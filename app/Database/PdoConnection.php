<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Database;
use PDO;

/**
 * Cầu nối tạm (P7, Q-P7-7): connection Laravel cho tiến trình CLI không boot Laravel.
 *
 * shortcut: xóa khi `bin/expire-*.php` và `bin/reconcile-payments.php` thành lệnh artisan (P10).
 */
final class PdoConnection
{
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
