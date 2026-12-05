<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Bản tiếng Anh của tên, mô tả phim và tên thể loại, để trang công khai hiện theo ngôn ngữ người xem chọn.
// Cột chính (`title`, `overview`, `name`) vẫn là bản tiếng Việt; NULL ở cột `_en` nghĩa là dùng bản tiếng Việt.
// `title_en` 200 ký tự cho khớp giới hạn tên phim mới (`showtimes.movie_title_snapshot`).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movies', static function (Blueprint $table): void {
            $table->string('title_en', 200)->nullable()->after('title');
            $table->text('overview_en')->nullable()->after('overview');
        });
        Schema::table('genres', static function (Blueprint $table): void {
            $table->string('name_en', 80)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('genres', static function (Blueprint $table): void {
            $table->dropColumn('name_en');
        });
        Schema::table('movies', static function (Blueprint $table): void {
            $table->dropColumn(['title_en', 'overview_en']);
        });
    }
};
