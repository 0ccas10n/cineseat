<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Poster bản tiếng Anh cho trang chọn `en`; `poster_path` là poster bản tiếng Việt. NULL thì dùng `poster_path`.
// Cùng giới hạn 500 ký tự với `poster_path`.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movies', static function (Blueprint $table): void {
            $table->string('poster_path_en', 500)->nullable()->after('poster_path');
        });
    }

    public function down(): void
    {
        Schema::table('movies', static function (Blueprint $table): void {
            $table->dropColumn('poster_path_en');
        });
    }
};
