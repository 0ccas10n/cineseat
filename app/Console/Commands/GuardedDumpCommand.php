<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Database\MigrationGuard;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Console\DumpCommand;
use RuntimeException;

final class GuardedDumpCommand extends DumpCommand
{
    private ?string $finalPath = null;
    private ?string $temporaryPath = null;

    public function handle(ConnectionResolverInterface $connections, Dispatcher $dispatcher)
    {
        // Từ chối prune trước khi Laravel kết nối DB hoặc ghi file dump.
        $reason = MigrationGuard::refusal('schema:dump', $this->option('prune'), false, 0);
        if ($reason !== null) {
            $this->error($reason);

            return self::FAILURE;
        }

        try {
            $result = parent::handle($connections, $dispatcher);

            // shortcut: rename lỗi (vd --path là thư mục) vẫn in "dumped successfully" trước lỗi, nâng cấp khi CI/công cụ đọc output thay exit code.
            if ($result === self::SUCCESS && !@rename($this->temporaryPath, $this->finalPath)) {
                throw new RuntimeException("Cannot publish the schema dump to {$this->finalPath}.");
            }

            return $result;
        } finally {
            if ($this->temporaryPath !== null && is_file($this->temporaryPath)) {
                // Giữ nguyên lỗi từ Laravel hoặc listener nếu việc dọn file cũng lỗi.
                @unlink($this->temporaryPath);
            }

            $this->finalPath = null;
            $this->temporaryPath = null;
        }
    }

    protected function path(Connection $connection): string
    {
        // Laravel ghi dump trước khi phát SchemaDumped, nên listener phải nhận file tạm.
        $this->finalPath = parent::path($connection);
        $this->temporaryPath = $this->finalPath . '.tmp-' . bin2hex(random_bytes(6));

        return $this->temporaryPath;
    }
}
