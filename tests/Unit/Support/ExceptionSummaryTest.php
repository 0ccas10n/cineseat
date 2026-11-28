<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Support\ExceptionSummary;
use Exception;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * @group unit
 *
 * ExceptionSummary (F1c D11): chuỗi log an toàn cho exception — chỉ class, code an toàn,
 * SQLSTATE/mã driver của PDO và class của exception trước đó; không bao giờ có message.
 */
final class ExceptionSummaryTest extends TestCase
{
    public function testPlainExceptionHasClassAndCodeOnly(): void
    {
        $this->assertSame(
            'class=RuntimeException code=42',
            ExceptionSummary::of(new RuntimeException('mail a.b@example.test token f1cSENT', 42))
        );
    }

    public function testPdoExceptionKeepsSqlstateAndDriverCodeOnly(): void
    {
        $e = new PDOException(
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x.y@example.test' for key 'uq_users_email'"
        );
        $e->errorInfo = ['23000', 1062, "Duplicate entry 'x.y@example.test' for key 'uq_users_email'"];
        (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '23000');

        $summary = ExceptionSummary::of($e);

        $this->assertSame('class=PDOException code=23000 sqlstate=23000 driver=1062', $summary);
        $this->assertStringNotContainsString('x.y@example.test', $summary);
    }

    public function testUnsafeStringCodeIsReplaced(): void
    {
        $e = new class ('boom') extends Exception {
            /** @var mixed */
            protected $code = 'leak f1cSENT';
        };

        $summary = ExceptionSummary::of($e);

        $this->assertStringContainsString('code=?', $summary);
        $this->assertStringNotContainsString('f1cSENT', $summary);
    }

    public function testPreviousClassOnly(): void
    {
        $this->assertSame(
            'class=RuntimeException code=0 prev=PDOException',
            ExceptionSummary::of(new RuntimeException('outer f1cA', 0, new PDOException('inner f1cB')))
        );
    }

    public function testMalformedErrorInfoIsIgnored(): void
    {
        $e = new PDOException('secret f1cC');
        $e->errorInfo = ['bad state!', 'x', 'secret f1cC'];

        $summary = ExceptionSummary::of($e);

        $this->assertStringNotContainsString('sqlstate=', $summary);
        $this->assertStringNotContainsString('driver=', $summary);
        $this->assertStringNotContainsString('f1cC', $summary);
    }
}
