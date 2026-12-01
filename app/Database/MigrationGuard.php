<?php

declare(strict_types=1);

namespace App\Database;

final class MigrationGuard
{
    /** $objectCount không tính base table của Laravel migration repository. */
    public static function refusal(string $command, bool $prune, bool $hasRunAnyMigrations, int $objectCount): ?string
    {
        if ($command === 'schema:dump' && $prune) {
            return 'schema:dump --prune would delete the legacy migration files.';
        }

        if ($command === 'migrate' && !$hasRunAnyMigrations && $objectCount > 0) {
            return 'Refusing to migrate a non-empty database without migration history. Run cinema:baseline-mark.';
        }

        return null;
    }
}
