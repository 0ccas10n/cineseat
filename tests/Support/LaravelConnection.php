<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Database\UtcMySqlConnection;
use PDO;

/**
 * Connection Laravel dựng trên đúng PDO của test/worker (P6 T8–T9), để service viết trên `Connection`
 * vẫn chạy trên PDO tiêm lỗi hoặc PDO đang giữ advisory lock của fixture — KHÔNG phải code production.
 *
 * Service bỏ connection sau lỗi commit/rollback; lần dùng sau nối lại bằng PDO mới theo env
 * `CINEMA_DB_*` (PDO cũ của test không bị đóng).
 */
final class LaravelConnection
{
    public static function on(PDO $pdo, string $name = 'test'): UtcMySqlConnection
    {
        $connection = new UtcMySqlConnection(
            $pdo,
            (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
            '',
            ['driver' => 'mysql', 'name' => $name]
        );
        $connection->setReconnector(static function (UtcMySqlConnection $connection): void {
            $connection->setPdo(new PDO(
                sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    getenv('CINEMA_DB_HOST') ?: 'db',
                    getenv('CINEMA_DB_PORT') ?: '3306',
                    getenv('CINEMA_DB_NAME') ?: 'cinema_booking_test'
                ),
                (string) getenv('CINEMA_DB_USER'),
                (string) getenv('CINEMA_DB_PASSWORD'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            ));
        });

        return $connection;
    }
}
