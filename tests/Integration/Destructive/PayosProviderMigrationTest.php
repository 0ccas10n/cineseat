<?php

declare(strict_types=1);

namespace App\Tests\Integration\Destructive;

use App\Tests\Support\DestructiveDatabaseTrait;
use PHPUnit\Framework\TestCase;

/**
 * @group destructive
 *
 * Migration payOS (M4, Q17): up → down → up trên database dùng một lần; down từ chối khi còn dòng payOS.
 */
final class PayosProviderMigrationTest extends TestCase
{
    use DestructiveDatabaseTrait;

    private const WITHOUT_PAYOS = ['momo', 'vnpay', 'fake'];
    private const WITH_PAYOS = ['momo', 'vnpay', 'fake', 'payos'];

    public function test_down_removes_payos_and_up_restores_it(): void
    {
        $this->artisanOk('migrate');
        $this->assertProviders(self::WITH_PAYOS);

        // Hai bước: gỡ migration xóa bảng cũ (chạy sau) rồi tới payos.
        $this->artisanOk('migrate:rollback', ['--step=2', '--force']);
        $this->assertProviders(self::WITHOUT_PAYOS);

        $this->artisanOk('migrate');
        $this->assertProviders(self::WITH_PAYOS);
    }

    /** @return iterable<string,array{string}> */
    public static function payosTables(): iterable
    {
        yield 'payment_transactions' => [
            "INSERT INTO payment_transactions (public_code, booking_id, provider, merchant_account_code,
                    protocol_version, merchant_ref, amount_vnd, status, request_id, encryption_key_id)
             VALUES ('m4', 1, 'payos', 'M4', 'v2', 'm4', 1000, 'failed', 'm4', 'k1')",
        ];
        yield 'refunds' => [
            "INSERT INTO refunds (public_code, transaction_id, amount_vnd, refund_ref, provider,
                    merchant_account_code, reason)
             VALUES ('m4', 1, 1000, 'm4', 'payos', 'M4', 'm4')",
        ];
    }

    /** @dataProvider payosTables */
    public function test_down_refuses_while_a_payos_row_exists(string $insert): void
    {
        $this->artisanOk('migrate');
        // Chỉ cần một dòng mang provider payos; bỏ kiểm FK để khỏi dựng cả đơn và suất.
        $this->pdo()->exec('SET FOREIGN_KEY_CHECKS=0');
        $this->assertSame(1, $this->pdo()->exec($insert));
        $this->pdo()->exec('SET FOREIGN_KEY_CHECKS=1');

        $run = $this->artisan('migrate:rollback', ['--step=2', '--force']);

        $this->assertNotSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('provider=payos', $run['stdout'] . $run['stderr']);
        $this->assertProviders(self::WITH_PAYOS);
    }

    /**
     * Cả hai CHECK cho phép đúng tập provider này, không hơn không kém.
     *
     * @param list<string> $expected
     */
    private function assertProviders(array $expected): void
    {
        $statement = $this->pdo()->prepare(
            'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?'
        );
        foreach (['ck_payment_transactions_provider', 'ck_refunds_provider'] as $name) {
            $statement->execute([$name]);
            $clause = $statement->fetchColumn();
            $this->assertIsString($clause, "Thiếu CHECK {$name}.");
            // So cả biểu thức (bắt được `NOT IN` hay giá trị lạ), chỉ bỏ phần MySQL thêm: `_utf8mb4\'momo\'`.
            $this->assertSame(
                "(provider in ('" . implode("','", $expected) . "'))",
                str_replace(['_utf8mb4', '\\', '`provider`'], ['', '', 'provider'], $clause),
                $name
            );
        }
    }

    /** @param list<string> $arguments */
    private function artisanOk(string $command, array $arguments = []): void
    {
        $run = $this->artisan($command, $arguments);
        $this->assertSame(0, $run['exit'], $this->describe($run));
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int|null, stdout: string, stderr: string, timedOut: bool, pid: int, elapsed: float}
     */
    private function artisan(string $command, array $arguments = []): array
    {
        return $this->cli([PHP_BINARY, 'artisan', $command, '--no-interaction', ...$arguments], []);
    }
}
