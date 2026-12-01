<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Từ chối trước khi transaction mở kết nối tới database bị cấm.
        SeedGuard::assertConfigured(getenv('CINEMA_APP_ENV') ?: '', DB::connection()->getDatabaseName());

        // Nếu seed danh mục lỗi, rollback cả các vai trò được thêm cùng lượt.
        DB::transaction(fn () => $this->call([RoleSeeder::class, DevCatalogSeeder::class]));
    }
}
