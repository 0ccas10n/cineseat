<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final class SeedGuard
{
    private const EXPECTED_DATABASE = 'cinema_booking_test';

    private const FORBIDDEN_DATABASES = [
        'cinema_booking', 'mysql', 'information_schema', 'performance_schema', 'sys',
    ];

    private const EXPECTED_TABLES = [
        'cinemas', 'genres', 'movie_genres', 'movies', 'roles', 'rooms', 'seat_types', 'seats',
    ];

    public static function assertEnv(string $appEnv): void
    {
        if (!in_array($appEnv, ['dev', 'test'], true)) {
            throw new RuntimeException("CINEMA_APP_ENV must be one of dev|test; got '{$appEnv}'.");
        }
    }

    public static function assert(ConnectionInterface $db, string $appEnv): void
    {
        self::assertEnv($appEnv);

        $database = $db->getDatabaseName();
        if ($database === '') {
            throw new RuntimeException('CINEMA_DB_NAME is empty.');
        }
        if (in_array($database, self::FORBIDDEN_DATABASES, true)) {
            throw new RuntimeException("Refusing to seed against forbidden database: {$database}.");
        }

        // Xác minh trên kết nối ghi để không kiểm tra nhầm schema của replica.
        $actualDatabase = (string) $db->scalar('SELECT DATABASE()', [], false);
        if ($actualDatabase !== self::EXPECTED_DATABASE) {
            throw new RuntimeException(
                "Actual database on connection is '{$actualDatabase}', "
                . "expected '" . self::EXPECTED_DATABASE . "'. Refusing to seed."
            );
        }

        $existing = [];
        foreach ($db->select('SHOW TABLES', [], false) as $row) {
            $existing[] = array_values((array) $row)[0];
        }
        $missing = array_diff(self::EXPECTED_TABLES, $existing);
        if ($missing !== []) {
            throw new RuntimeException(
                'Schema not ready. Missing: ' . implode(', ', $missing) . '. Run: php bin/migrate.php up'
            );
        }
    }
}
