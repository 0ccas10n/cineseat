<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Demo\DemoDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Nạp dữ liệu demo nghiệm thu. Chỉ chạy ở môi trường dev/test, phải truyền đúng tên database đang kết nối,
 * mật khẩu tài khoản lấy từ biến môi trường CINEMA_DEMO_PASSWORD. Chỉ thêm, chạy lại không nhân đôi.
 * Exit: 0 ổn, 1 lỗi, 2 thiếu hoặc sai tham số/mật khẩu.
 */
final class DemoSeed extends Command
{
    protected $signature = 'cinema:demo-seed {--database= : Tên database đang kết nối (bắt buộc, chống chạy nhầm)}';

    protected $description = 'Nạp dữ liệu demo (phim, rạp, suất 7 ngày, tài khoản) cho dev/test';

    public function handle(): int
    {
        $password = (string) (getenv('CINEMA_DEMO_PASSWORD') ?: '');
        if (strlen($password) < DemoDataSeeder::MIN_PASSWORD_LENGTH) {
            $this->error('[demo-seed] Thiếu CINEMA_DEMO_PASSWORD (tối thiểu ' . DemoDataSeeder::MIN_PASSWORD_LENGTH . ' ký tự).');

            return 2;
        }

        try {
            $connection = DB::connection();
            DemoDataSeeder::assertSafe(
                (string) getenv('CINEMA_APP_ENV'),
                (string) $this->option('database'),
                (string) $connection->scalar('SELECT DATABASE()', [], false)
            );
            $created = DemoDataSeeder::exclusively($connection, fn () => (new DemoDataSeeder($connection))->seed($password));
        } catch (Throwable $e) {
            $this->error('[demo-seed] ' . get_class($e) . ': ' . $e->getMessage());

            return 1;
        }

        $this->line(implode(' ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($created), $created)));

        return 0;
    }
}
