<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PDO;
use RuntimeException;

final class VerifyDatabaseIdentity
{
    public static function assert(PDO $pdo, string $expectedDb = 'cinema_booking_test'): void
    {
        if (getenv('CINEMA_VERIFY_STACK') !== '1') {
            throw new RuntimeException('CINEMA_VERIFY_STACK phải = 1');
        }

        $expectedUuid = getenv('CINEMA_VERIFY_SERVER_UUID');
        if (!is_string($expectedUuid) || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $expectedUuid) !== 1) {
            throw new RuntimeException('CINEMA_VERIFY_SERVER_UUID thiếu hoặc không phải UUID canonical lowercase');
        }

        $statement = $pdo->query('SELECT DATABASE() AS db, @@server_uuid AS uuid');
        $identity = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        if ($identity === false || $identity['db'] !== $expectedDb) {
            throw new RuntimeException("DATABASE() phải = {$expectedDb}");
        }
        if ($identity['uuid'] !== $expectedUuid) {
            throw new RuntimeException('@@server_uuid khác CINEMA_VERIFY_SERVER_UUID');
        }
    }
}
