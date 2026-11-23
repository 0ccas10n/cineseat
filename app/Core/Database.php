<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Database — singleton PDO kết nối MySQL.
 *
 * Quy tắc (theo yêu cầu giai đoạn 2, mục 2):
 * - Cung cấp kết nối PDO duy nhất cho cả request (singleton).
 * - Đọc cấu hình từ config/cinema/database.php (do bootstrap của public/index.php nạp).
 *   Cấu hình trả về mảng: host, port, name, user, password, charset.
 *   Nếu thiếu password, throw RuntimeException — TUYỆT ĐỐI không fallback
 *   giá trị mặc định (chống lộ mật khẩu khi config lỗi).
 * - KHÔNG in DSN, mật khẩu, stack trace ra response công khai. Lỗi PDO chỉ
 *   được log nội bộ; controller chỉ nhận trạng thái thất bại (qua exception
 *   hoặc cờ), tự quyết định trả HTTP 503 với thông bại tối thiểu.
 * - Test cô lập: cho phép inject PDO qua constructor (cheat mở) để test
 *   có thể thay thế bằng PDO trỏ DSN sai mà không cần dừng/xóa DB thật.
 */
final class Database
{
    private ?PDO $pdo = null;
    /** @var array<string, mixed>|null */
    private ?array $config;

    /**
     * @param array<string, mixed>|null $config Nếu null, lấy từ getenv().
     * @param PDO|null $pdoInject Cho phép inject PDO đã sẵn (test).
     */
    public function __construct(?array $config = null, ?PDO $pdoInject = null)
    {
        $this->config = $config;
        $this->pdo = $pdoInject;
    }

    public static function fromConfig(array $config): self
    {
        return new self($config);
    }

    /**
     * Trả về kết nối PDO. Lazy connect ở lần gọi đầu tiên.
     * Ném RuntimeException nếu thiếu cấu hình bắt buộc.
     * Ném PDOException nếu kết nối thất bại (do PDO::ERRMODE_EXCEPTION).
     */
    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $cfg = $this->loadConfig();
        $this->validateConfig($cfg);

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            (int) $cfg['port'],
            $cfg['name'],
            $cfg['charset']
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => (int) ($cfg['timeout'] ?? 5),
        ];

        // PDO::__construct sẽ ném PDOException nếu DSN/credential sai.
        // Caller bắt PDOException → controller quyết định trả 503.
        $this->pdo = new PDO($dsn, (string) $cfg['user'], (string) $cfg['password'], $options);
        return $this->pdo;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->loadConfig();
    }

    /**
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $password = getenv('CINEMA_DB_PASSWORD') ?: '';
        if ($password === '') {
            throw new RuntimeException('CINEMA_DB_PASSWORD is empty in environment.');
        }

        return [
            'host' => getenv('CINEMA_DB_HOST') ?: 'db',
            'port' => (int) (getenv('CINEMA_DB_PORT') ?: 3306),
            'name' => getenv('CINEMA_DB_NAME') ?: 'cinema_booking',
            'user' => getenv('CINEMA_DB_USER') ?: '',
            'password' => $password,
            'charset' => 'utf8mb4',
            'timeout' => 5,
        ];
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function validateConfig(array $cfg): void
    {
        foreach (['host', 'port', 'name', 'user', 'password', 'charset'] as $key) {
            if (!isset($cfg[$key]) || $cfg[$key] === '') {
                throw new RuntimeException("Database config missing required key: {$key}");
            }
        }
    }
}
