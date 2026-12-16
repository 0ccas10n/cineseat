<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Tests\Support\TestDatabase as Database;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Migration 2026_12_07_000008: cột `users.google_sub` cho đăng nhập Google (Q21) và `password_hash` được NULL cho tài
 * khoản chỉ dùng Google. Chỉ đọc `information_schema` của cinema_booking_test, không ghi dữ liệu.
 */
final class GoogleSignInColumnsTest extends TestCase
{
    public function test_users_has_unique_nullable_google_sub_and_nullable_password(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = 'cinema_booking_test';
        $pdo = (new Database($config))->pdo();
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());

        $columns = $pdo->prepare(
            "SELECT COLUMN_NAME, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME IN (?, ?) ORDER BY COLUMN_NAME"
        );
        $columns->execute(['google_sub', 'password_hash']);
        $this->assertSame(
            [['google_sub', 'YES', 255], ['password_hash', 'YES', 255]],
            array_map(
                static fn (array $row): array => [$row[0], $row[1], (int) $row[2]],
                $columns->fetchAll(\PDO::FETCH_NUM)
            )
        );

        $index = $pdo->query(
            "SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uq_users_google_sub'
             GROUP BY INDEX_NAME, NON_UNIQUE"
        )->fetchAll(\PDO::FETCH_NUM);
        $this->assertSame([['uq_users_google_sub', 0, 'google_sub']], array_map(
            static fn (array $row): array => [$row[0], (int) $row[1], $row[2]],
            $index
        ));
    }
}
