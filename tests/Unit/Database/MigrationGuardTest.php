<?php

declare(strict_types=1);

namespace App\Tests\Unit\Database;

use App\Database\MigrationGuard;
use PHPUnit\Framework\TestCase;

final class MigrationGuardTest extends TestCase
{
    public function test_migrate_refused_on_unmarked_non_empty_db(): void
    {
        $reason = MigrationGuard::refusal('migrate', false, false, 30);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('cinema:baseline-mark', $reason);
    }

    public function test_migrate_allowed_on_empty_db(): void
    {
        $this->assertNull(MigrationGuard::refusal('migrate', false, false, 0));
    }

    public function test_migrate_allowed_after_marking(): void
    {
        $this->assertNull(MigrationGuard::refusal('migrate', false, true, 37));
    }

    public function test_dump_with_prune_refused(): void
    {
        // Chỉ kiểm tra quyết định, vì lệnh thật có thể xóa file SQL trong bind mount.
        $reason = MigrationGuard::refusal('schema:dump', true, false, 0);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('--prune', $reason);
    }

    public function test_dump_without_prune_allowed(): void
    {
        $this->assertNull(MigrationGuard::refusal('schema:dump', false, false, 30));
    }
}
