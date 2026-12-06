<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Đăng nhập bằng Google (Q21): lưu `sub` của Google làm định danh vì email bên Google có thể đổi.
// Tài khoản tạo qua Google không có mật khẩu nên `password_hash` phải được NULL.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', static function (Blueprint $table): void {
            $table->string('password_hash', 255)->nullable()->change();
            $table->string('google_sub', 255)->nullable()->after('password_hash');
            $table->unique('google_sub', 'uq_users_google_sub');
        });
    }

    public function down(): void
    {
        // Trả về NOT NULL sẽ hỏng khi còn tài khoản chỉ dùng Google, nên từ chối thay vì tự xóa tài khoản.
        if (DB::table('users')->whereNull('password_hash')->exists()) {
            throw new RuntimeException('Còn tài khoản chỉ dùng Google (password_hash NULL); không thể rollback.');
        }
        Schema::table('users', static function (Blueprint $table): void {
            $table->dropUnique('uq_users_google_sub');
            $table->dropColumn('google_sub');
            $table->string('password_hash', 255)->nullable(false)->change();
        });
    }
};
