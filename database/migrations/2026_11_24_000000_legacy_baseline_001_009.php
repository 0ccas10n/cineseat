<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

// Marker chỉ ghi nhận schema đã có từ SQL legacy hoặc schema dump.
return new class extends Migration
{
    public function up(): void
    {
        throw new RuntimeException(
            'Use database/schema/mysql-schema.sql for a fresh database or cinema:baseline-mark for a legacy database.',
        );
    }

    public function down(): void
    {
        throw new RuntimeException('The legacy baseline cannot be rolled back through Laravel.');
    }
};
