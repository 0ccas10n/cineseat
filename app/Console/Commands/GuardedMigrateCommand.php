<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Database\MigrationGuard;
use App\Database\MigrationRefusedException;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Throwable;

final class GuardedMigrateCommand extends MigrateCommand
{
    // shortcut: chép luồng điều khiển của MigrateCommand::handle() trong Laravel 13.43.0, đối chiếu lại khi nâng framework.
    public function handle(): int
    {
        if (!$this->confirmToProceed()) {
            return self::FAILURE;
        }

        try {
            $this->runMigrations();
        } catch (Throwable $e) {
            // Guard phải giữ exit khác 0 kể cả khi caller dùng --graceful.
            if ($e instanceof MigrationRefusedException || !$this->option('graceful')) {
                throw $e;
            }

            $this->components->warn($e->getMessage());
        }

        return self::SUCCESS;
    }

    protected function prepareDatabase()
    {
        // Kiểm tra trước migrate:install, kể cả khi --pretend bỏ qua bước nạp schema.
        if (!$this->repositoryExists() || !$this->migrator->hasRunAnyMigrations()) {
            $connection = $this->migrator->resolveConnection($this->option('database'));
            $repository = $connection->getTablePrefix() . config('database.migrations.table', 'migrations');
            $objects = $connection->selectFromWriteConnection('SHOW FULL TABLES');
            $objectCount = count($objects);
            foreach ($objects as $object) {
                [$name, $type] = array_values((array) $object);
                if ($name === $repository && $type === 'BASE TABLE') {
                    $objectCount--;
                    break;
                }
            }

            $reason = MigrationGuard::refusal('migrate', false, false, $objectCount);
            if ($reason !== null) {
                throw new MigrationRefusedException($reason);
            }
        }

        parent::prepareDatabase();
    }
}
