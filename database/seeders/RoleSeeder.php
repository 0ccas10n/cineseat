<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $db = DB::connection();
        // Kiểm tra cả khi Artisan gọi trực tiếp bằng --class.
        SeedGuard::assert($db, getenv('CINEMA_APP_ENV') ?: '');

        $db->transaction(function () use ($db): void {
            $now = $db->raw('UTC_TIMESTAMP(6)');
            // Vai trò theo seedRoles trong seed_runner.php.
            $roles = [
                'admin' => 'Quản trị viên',
                'staff' => 'Nhân viên rạp',
                'customer' => 'Khách hàng',
            ];
            foreach ($roles as $code => $name) {
                if (!$db->table('roles')->useWritePdo()->where('code', $code)->exists()) {
                    $db->table('roles')->insert([
                        'code' => $code,
                        'name' => $name,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }
}
