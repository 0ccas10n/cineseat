<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        SeedGuard::assertEnv(getenv('CINEMA_APP_ENV') ?: '');

        // Nếu seed danh mục lỗi, rollback cả các vai trò được thêm cùng lượt.
        DB::transaction(fn () => $this->call([RoleSeeder::class, DevCatalogSeeder::class]));
    }
}
