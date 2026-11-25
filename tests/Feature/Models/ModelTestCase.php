<?php

declare(strict_types=1);

namespace App\Tests\Feature\Models;

use App\Tests\Support\GuardedTransaction;
use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;

abstract class ModelTestCase extends TestCase
{
    protected ?Connection $connection = null;

    protected ?PDO $transactionPdo = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = DB::connection('mysql');
        $this->transactionPdo = GuardedTransaction::open(
            $this->connection,
            VerifyDatabaseIdentity::assert(...),
        );
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionPdo !== null) {
                GuardedTransaction::close($this->connection, $this->transactionPdo);
            }
        } finally {
            parent::tearDown();
        }
    }
}
