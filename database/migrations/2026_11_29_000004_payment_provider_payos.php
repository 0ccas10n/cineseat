<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// M4 (Q17): thêm 'payos' vào hai CHECK provider. DDL của MySQL commit ngầm từng câu nên down() kiểm dữ liệu
// trước mọi ALTER; up() gỡ rồi tạo lại CHECK nên chạy lại được trên schema đã có 'payos'.
return new class extends Migration
{
    private const CHECKS = [
        'payment_transactions' => 'ck_payment_transactions_provider',
        'refunds' => 'ck_refunds_provider',
    ];

    public function up(): void
    {
        $this->allow("'momo', 'vnpay', 'fake', 'payos'");
    }

    public function down(): void
    {
        foreach (array_keys(self::CHECKS) as $table) {
            if (DB::table($table)->where('provider', 'payos')->exists()) {
                throw new RuntimeException("Còn dòng provider=payos trong {$table}; không đổi gì.");
            }
        }
        $this->allow("'momo', 'vnpay', 'fake'");
    }

    private function allow(string $providers): void
    {
        foreach (self::CHECKS as $table => $check) {
            DB::statement(
                "ALTER TABLE {$table} DROP CHECK {$check}, ADD CONSTRAINT {$check} CHECK (provider IN ({$providers}))"
            );
        }
    }
};
