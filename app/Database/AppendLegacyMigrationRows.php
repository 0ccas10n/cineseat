<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\Events\SchemaDumped;
use RuntimeException;

// Giữ lịch sử migration 001–009 trong dump: DB nạp từ dump có `schema_migrations` như DB cũ.
final class AppendLegacyMigrationRows
{
    public function handle(SchemaDumped $event): void
    {
        $connection = $event->connection;
        if (!$connection->getSchemaBuilder()->hasTable('schema_migrations')) {
            return;
        }

        $rows = $connection->table('schema_migrations')
            ->useWritePdo()
            ->orderBy('version')
            ->get(['version', 'applied_at', 'checksum']);
        $pdo = $connection->getPdo();
        $sql = '';
        foreach ($rows as $row) {
            $version = $pdo->quote($row->version);
            $appliedAt = $pdo->quote($row->applied_at);
            $checksum = $pdo->quote($row->checksum);
            if ($version === false || $appliedAt === false || $checksum === false) {
                throw new RuntimeException('Cannot quote legacy migration history for the schema dump.');
            }

            $sql .= 'INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) '
                . "VALUES ({$version}, {$appliedAt}, {$checksum});\n";
        }

        if ($sql !== '' && file_put_contents($event->path, $sql, FILE_APPEND | LOCK_EX) !== strlen($sql)) {
            throw new RuntimeException("Cannot append legacy migration history to {$event->path}.");
        }
    }
}
