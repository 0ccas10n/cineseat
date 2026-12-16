<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Crypto\TokenVault;
use App\Services\Demo\DemoDataSeeder;
use App\Services\Demo\DemoScenarioRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Chạy kịch bản demo (đơn đã trả, thư lỗi, thu tiền muộn) qua service và cổng giả, sau `cinema:demo-seed`.
 * Cùng chốt an toàn với demo-seed; chạy lại không tạo thêm. Exit: 0 ổn, 1 lỗi.
 */
final class DemoScenarios extends Command
{
    protected $signature = 'cinema:demo-scenarios {--database= : Tên database đang kết nối (bắt buộc, chống chạy nhầm)}';

    protected $description = 'Chạy kịch bản demo qua cổng thanh toán giả (dev/test)';

    public function handle(): int
    {
        // Cùng điều kiện bật như demo-seed: chỉ chạy khi người vận hành đặt mật khẩu demo (biến này mặc định trống).
        if (!DemoDataSeeder::passwordIsLongEnough((string) (getenv('CINEMA_DEMO_PASSWORD') ?: ''))) {
            $this->error('[demo-scenarios] Thiếu CINEMA_DEMO_PASSWORD (tối thiểu ' . DemoDataSeeder::MIN_PASSWORD_LENGTH . ' ký tự).');

            return 2;
        }
        $environment = (string) getenv('CINEMA_APP_ENV');
        try {
            $connection = DB::connection();
            DemoDataSeeder::assertSafe($environment, (string) $this->option('database'),
                (string) $connection->scalar('SELECT DATABASE()', [], false));
            $results = DemoDataSeeder::exclusively($connection, fn () => (new DemoScenarioRunner(
                $connection,
                app(TokenVault::class),
                $environment,
                (array) config('cinema.payment.fake')
            ))->run());
        } catch (Throwable $e) {
            $this->error('[demo-scenarios] ' . get_class($e) . ': ' . $e->getMessage());

            return 1;
        }
        $incomplete = false;
        foreach ($results as $name => $result) {
            $this->line("{$name}: {$result}");
            $incomplete = $incomplete || str_starts_with($result, DemoScenarioRunner::INCOMPLETE);
        }

        return $incomplete ? 1 : 0;
    }
}
