<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Database\MigrationGuard;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Console\DumpCommand;

final class GuardedDumpCommand extends DumpCommand
{
    public function handle(ConnectionResolverInterface $connections, Dispatcher $dispatcher)
    {
        // Từ chối prune trước khi Laravel kết nối DB hoặc ghi file dump.
        $reason = MigrationGuard::refusal('schema:dump', $this->option('prune'), false, 0);
        if ($reason !== null) {
            $this->error($reason);

            return self::FAILURE;
        }

        return parent::handle($connections, $dispatcher);
    }
}
