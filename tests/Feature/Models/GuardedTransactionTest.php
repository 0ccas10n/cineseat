<?php

declare(strict_types=1);

namespace App\Tests\Feature\Models;

use App\Tests\Support\GuardedTransaction;
use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

final class GuardedTransactionTest extends TestCase
{
    private ?Connection $connection = null;

    private ?PDO $heldPdo = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = DB::connection('mysql');
        VerifyDatabaseIdentity::assert($this->connection->getPdo());
        self::assertSame(0, $this->connection->transactionLevel());
    }

    protected function tearDown(): void
    {
        try {
            try {
                if ($this->heldPdo instanceof PDO && $this->heldPdo->inTransaction()) {
                    $this->heldPdo->rollBack();
                }
            } finally {
                $rawPdo = $this->connection?->getRawPdo();
                if ($rawPdo instanceof PDO && $rawPdo !== $this->heldPdo && $rawPdo->inTransaction()) {
                    $rawPdo->rollBack();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_refuses_wrong_database(): void
    {
        $pdo = $this->connection->getPdo();
        $caught = null;
        try {
            VerifyDatabaseIdentity::assert($pdo, 'cinema_booking');
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertInstanceOf(RuntimeException::class, $caught);
        self::assertSame('DATABASE() phải = cinema_booking', $caught->getMessage());
        self::assertSame(0, $this->connection->transactionLevel());
        self::assertFalse($pdo->inTransaction());
    }

    public function test_no_transaction_when_verify_fails(): void
    {
        $verifyError = new RuntimeException('verify');
        $caught = null;
        try {
            GuardedTransaction::open($this->connection, static fn (PDO $pdo) => throw $verifyError);
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertSame($verifyError, $caught);
        self::assertSame(0, $this->connection->transactionLevel());
        self::assertFalse($this->connection->getPdo()->inTransaction());
    }

    public function test_refuses_when_pdo_already_in_transaction(): void
    {
        $this->heldPdo = $this->connection->getPdo();
        $this->heldPdo->beginTransaction();
        self::assertSame(0, $this->connection->transactionLevel());

        $verifyCalled = false;
        $caught = null;
        try {
            GuardedTransaction::open($this->connection, static function (PDO $pdo) use (&$verifyCalled): void {
                $verifyCalled = true;
            });
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertInstanceOf(LogicException::class, $caught);
        self::assertFalse($verifyCalled);
        self::assertTrue($this->heldPdo->inTransaction());
        self::assertSame(0, $this->connection->transactionLevel());
    }

    public function test_cleans_up_when_listener_throws_after_begin(): void
    {
        $listenerError = new RuntimeException('listener');
        $this->connection->getEventDispatcher()->listen(
            TransactionBeginning::class,
            static fn () => throw $listenerError,
        );

        $this->heldPdo = $this->connection->getPdo();
        $caught = null;
        try {
            GuardedTransaction::open($this->connection, VerifyDatabaseIdentity::assert(...));
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertSame($listenerError, $caught);
        self::assertFalse($this->heldPdo->inTransaction());
        self::assertSame(0, $this->connection->transactionLevel());
    }

    public function test_reconnect_blocked_while_open(): void
    {
        $this->heldPdo = GuardedTransaction::open($this->connection, VerifyDatabaseIdentity::assert(...));
        $caught = null;
        try {
            $this->connection->reconnect();
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertInstanceOf(LogicException::class, $caught);
        self::assertSame($this->heldPdo, $this->connection->getRawPdo());
        self::assertTrue($this->heldPdo->inTransaction());

        GuardedTransaction::close($this->connection, $this->heldPdo);

        self::assertFalse($this->heldPdo->inTransaction());
    }

    public function test_close_rolls_back_pdo_when_level_desynced(): void
    {
        $this->heldPdo = GuardedTransaction::open($this->connection, VerifyDatabaseIdentity::assert(...));
        $this->connection->setPdo($this->heldPdo);
        self::assertSame(0, $this->connection->transactionLevel());
        self::assertTrue($this->heldPdo->inTransaction());

        $caught = null;
        try {
            GuardedTransaction::close($this->connection, $this->heldPdo);
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertFalse($this->heldPdo->inTransaction());
        self::assertInstanceOf(LogicException::class, $caught);
    }
}
