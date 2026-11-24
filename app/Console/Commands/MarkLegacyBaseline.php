<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Database\LegacyBaseline;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Migrations\Migrator;

final class MarkLegacyBaseline extends Command
{
    use ConfirmableTrait;

    protected $signature = 'cinema:baseline-mark {--force : Run in production without confirmation}';

    protected $description = 'Record the Laravel baseline for an existing legacy database';

    public function handle(Migrator $migrator): int
    {
        if (!$this->confirmToProceed()) {
            return self::FAILURE;
        }

        return $migrator->usingConnection(null, function () use ($migrator): int {
            $connection = $migrator->resolveConnection(null);
            if (!$connection->getSchemaBuilder()->hasTable('schema_migrations')) {
                $this->error('Missing legacy migration table: schema_migrations.');

                return self::FAILURE;
            }

            $expected = LegacyBaseline::expectedVersions(database_path('migrations'));
            $legacyHistory = $connection->table('schema_migrations')->useWritePdo();
            $applied = $legacyHistory->pluck('checksum', 'version')->all();
            $reason = LegacyBaseline::mismatch($expected, $applied);
            if ($reason !== null) {
                $this->error($reason);

                return self::FAILURE;
            }

            $repository = $migrator->getRepository();
            if (!$repository->repositoryExists()) {
                // shortcut: hai lượt cùng tạo repository có thể làm một lượt lỗi (chạy lại là xong), nâng cấp
                // bằng cách tuần tự hóa bước tạo repository nếu quy trình cho phép nhiều lượt mark chạy đồng thời.
                // shortcut: lịch sử legacy đổi trước khi lấy khóa thì repository có thể còn rỗng (chạy lại khi lịch sử
                // hợp lệ), nâng cấp khi cho phép mark chạy song song với bin/migrate.php.
                $repository->createRepository();
            }

            $message = $connection->transaction(function () use ($legacyHistory, $expected, $repository): ?string {
                // Lượt thứ hai chờ FOR UPDATE rồi thấy marker.
                // Mất kết nối trong transaction thì Laravel ném lỗi, không chạy lại query.
                $applied = $legacyHistory->lockForUpdate()->pluck('checksum', 'version')->all();
                $reason = LegacyBaseline::mismatch($expected, $applied);
                if ($reason !== null) {
                    $this->error($reason);

                    return null;
                }

                $ran = $repository->getRan();
                if (in_array(LegacyBaseline::MARKER, $ran, true)) {
                    return 'Legacy baseline already marked.';
                }
                if ($ran !== []) {
                    $this->error('Laravel migration history exists without the legacy baseline marker.');

                    return null;
                }

                $repository->log(LegacyBaseline::MARKER, 1);

                return 'Legacy baseline marked.';
            });
            if ($message === null) {
                return self::FAILURE;
            }

            $this->info($message);

            return self::SUCCESS;
        });
    }
}
