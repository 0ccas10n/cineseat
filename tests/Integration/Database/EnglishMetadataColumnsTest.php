<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Tests\Support\TestDatabase as Database;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Migration 2026_12_05_000006 và 000007: cột bản tiếng Anh cho phim (tên, mô tả, poster) và thể loại. Chỉ đọc `information_schema` của
 * cinema_booking_test, không ghi dữ liệu.
 */
final class EnglishMetadataColumnsTest extends TestCase
{
    public function test_movies_and_genres_have_nullable_english_columns(): void
    {
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = 'cinema_booking_test';
        $pdo = (new Database($config))->pdo();
        $this->assertSame('cinema_booking_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());

        $statement = $pdo->prepare(
            'SELECT TABLE_NAME, COLUMN_NAME, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN (?, ?, ?, ?) ORDER BY TABLE_NAME, COLUMN_NAME'
        );
        $statement->execute(['title_en', 'overview_en', 'poster_path_en', 'name_en']);

        $this->assertSame(
            [
                ['genres', 'name_en', 'YES', 80],
                ['movies', 'overview_en', 'YES', 65535],
                ['movies', 'poster_path_en', 'YES', 500],
                ['movies', 'title_en', 'YES', 200],
            ],
            array_map(
                static fn (array $row): array => [$row[0], $row[1], $row[2], (int) $row[3]],
                $statement->fetchAll(\PDO::FETCH_NUM)
            )
        );
    }
}
