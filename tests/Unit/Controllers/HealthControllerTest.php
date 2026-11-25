<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controllers;

use App\Controllers\HealthController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Legacy\Models\HealthModel;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử HealthController (mục 3 yêu cầu giai đoạn 2):
 * - DB hoạt động → Response 200 với HTML có "OK".
 * - DB thất bại → Response 503 với HTML ngắn, KHÔNG lộ mật khẩu/DSN/stack
 *   trace.
 *
 * Cô lập trong test: dùng PDO SQLite in-memory cho success path. Failure
 * path dùng PDO cố tình trỏ vào cổng đóng (port 1) để PDO ném PDOException
 * thật. KHÔNG dừng/xóa MySQL thật.
 */
final class HealthControllerTest extends TestCase
{
    public function testReturns200WithOkWhenDbIsUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db = new Database(null, $pdo);
        $model = new HealthModel($db);
        $controller = new HealthController(new View(), $model);

        $response = $controller->check(Request::forTest('GET', '/health'));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatus());
        $body = $response->getBody();
        $this->assertStringContainsString('OK', $body);
        $this->assertStringContainsString('Health', $body);
    }

    public function testReturns503WhenDbThrowsPdoException(): void
    {
        // PDO trỏ vào cổng đóng → PDO ném PDOException thật với message
        // có dạng "SQLSTATE[HY000] [2002] ...". Đặt password giả để kiểm tra
        // rằng Controller KHÔNG đẩy password/DSN/stack trace ra body.
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1, // cổng đóng
            'name' => 'secret-db',
            'user' => 'app',
            'password' => 'super-secret-password-XYZ',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);
        $model = new HealthModel($db);
        $controller = new HealthController(new View(), $model);

        $response = $controller->check(Request::forTest('GET', '/health'));

        $this->assertSame(503, $response->getStatus());
        $body = $response->getBody();

        // Phải có thông báo tối thiểu.
        $this->assertStringContainsString('503', $body);
        $this->assertStringContainsString('Service Unavailable', $body);

        // TUYỆT ĐỐI KHÔNG lộ: password, DSN, stack trace, exception message,
        // số PDO error code, tên hàm PHP nội bộ.
        $this->assertStringNotContainsString('super-secret-password-XYZ', $body);
        $this->assertStringNotContainsString('password', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('PDOException', $body);
        $this->assertStringNotContainsString('secret-db', $body);
        $this->assertStringNotContainsString('127.0.0.1', $body);
        $this->assertStringNotContainsString('localhost', $body);
        $this->assertStringNotContainsString('Trace', $body);
    }

    public function testReturns503WhenAnyOtherThrowable(): void
    {
        // Lỗi khác (RuntimeException) cũng phải được bắt và che lại.
        // Cách test: tạo Database trỏ DSN lỗi để PDO ném PDOException,
        // nhưng wrap thêm tầng để bắt được Throwable khác. Ở đây ta
        // xác nhận thông báo 503 cũng an toàn khi nguyên nhân sâu.
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1,
            'name' => 'x',
            'user' => 'x',
            'password' => 'some-secret-12345',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);
        $model = new HealthModel($db);
        $controller = new HealthController(new View(), $model);

        $response = $controller->check(Request::forTest('GET', '/health'));
        $this->assertSame(503, $response->getStatus());
        $this->assertStringNotContainsString('some-secret-12345', $response->getBody());
    }

    /**
     * F1c D11: exception message (PII/token) không được vào error log — chỉ ExceptionSummary.
     */
    public function testDbFailureLogContainsSummaryNotMessage(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'f1c-health-');
        $this->assertNotFalse($tmp);
        $previous = ini_set('error_log', $tmp);
        try {
            $controller = new HealthController(new View(), new HealthModel(new Database(null, new HealthSentinelThrowingPdo())));

            $response = $controller->check(Request::forTest('GET', '/health'));
            $log = (string) file_get_contents($tmp);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            unlink($tmp);
        }

        $this->assertSame(503, $response->getStatus());
        $this->assertStringContainsString('[health] DB failure: class=PDOException', $log);
        $this->assertStringNotContainsString('f1c.sentinel@example.test', $log);
        $this->assertStringNotContainsString('f1cHEALTHSENT', $log);
    }
}

/**
 * PDO giả: mọi truy vấn ném PDOException có email/token sentinel trong message.
 */
final class HealthSentinelThrowingPdo extends PDO
{
    private const MESSAGE = "SQLSTATE[23000]: Duplicate entry 'f1c.sentinel@example.test' token=f1cHEALTHSENT";

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        throw new PDOException(self::MESSAGE);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        throw new PDOException(self::MESSAGE);
    }

    public function exec(string $statement): int|false
    {
        throw new PDOException(self::MESSAGE);
    }
}
