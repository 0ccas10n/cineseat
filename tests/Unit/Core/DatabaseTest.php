<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Kiểm thử App\Core\Database (mục 2 yêu cầu giai đoạn 2):
 * - cấu hình thiếu password → throw RuntimeException (không silent).
 * - PDO inject cho phép test cô lập, không dừng/xóa DB thật.
 * - khi DSN/credential sai, ném PDOException.
 * - KHÔNG bao giờ lộ password/DSN ra response.
 */
final class DatabaseTest extends TestCase
{
    public function testMissingPasswordInConfigThrowsRuntimeException(): void
    {
        $db = new Database([
            'host' => 'db',
            'port' => 3306,
            'name' => 'cinema_booking',
            'user' => 'cinema_app',
            'password' => '', // thiếu
            'charset' => 'utf8mb4',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/password/');
        $db->pdo();
    }

    public function testMissingRequiredKeyThrowsRuntimeException(): void
    {
        $db = new Database([
            'host' => 'db',
            'port' => 3306,
            'name' => 'cinema_booking',
            // thiếu user, password, charset
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/missing required key/');
        $db->pdo();
    }

    public function testInjectedPdoIsReturnedWithoutReconnecting(): void
    {
        // Dùng SQLite in-memory để test cô lập, KHÔNG đụng MySQL thật.
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $db = new Database(null, $pdo);
        $this->assertSame($pdo, $db->pdo());
    }

    public function testBadDsnFromConfigThrowsPdoException(): void
    {
        // Cấu hình hợp lệ về mặt validate() nhưng DSN sai → PDO ném PDOException.
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1, // cổng gần như chắc chắn không có MySQL
            'name' => 'cinema_booking',
            'user' => 'cinema_app',
            'password' => 'some-password',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);

        $this->expectException(PDOException::class);
        $db->pdo();
    }

    public function testPasswordNeverLeakedInErrorMessage(): void
    {
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1,
            'name' => 'cinema_booking',
            'user' => 'cinema_app',
            'password' => 'super-secret-password-XYZ',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);

        try {
            $db->pdo();
            $this->fail('Expected PDOException');
        } catch (PDOException $e) {
            // PDO/PDOException thường KHÔNG lộ password trong message, nhưng
            // xác minh rõ ràng.
            $this->assertStringNotContainsString('super-secret-password-XYZ', $e->getMessage());
        }
    }
}
