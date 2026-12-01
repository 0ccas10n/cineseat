<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\BoundedOptions;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Đối soát thanh toán từ DB, không tạo attempt mới; chỉ in bộ đếm. Exit: 0 ổn, 1 có attempt lỗi hoặc lỗi
 * DB/cấu hình, 2 giá trị tham số sai.
 */
final class ReconcilePayments extends Command
{
    use BoundedOptions;

    protected $signature = 'cinema:reconcile-payments
        {--limit=20 : Số attempt tối đa mỗi lần (1..20)}
        {--budget=20 : Số giây tối đa cho một lượt (1..20)}';

    protected $description = 'Đối soát các lần thanh toán chưa có kết quả';

    public function handle(): int
    {
        $limit = $this->boundedOption('limit', 20);
        $budget = $this->boundedOption('budget', 20);
        if ($limit === null || $budget === null) {
            $this->errorLine('[reconcile-payments] Dùng --limit=1..20 --budget=1..20.');

            return self::INVALID;
        }

        try {
            // Dựng trong `try`: cấu hình khóa hoặc cổng sai chỉ được lộ tên class lỗi.
            $connection = DB::connection();
            $registry = app(PaymentGatewayRegistry::class);
            $service = new PaymentService($connection, $registry, app(TokenVault::class));
            $run = (new PaymentReconciler($connection, $registry, $service))->run($limit, $budget);
        } catch (Throwable $e) {
            $this->errorLine('[reconcile-payments] Lỗi đối soát: ' . get_class($e));

            return self::FAILURE;
        }

        $this->line(implode(' ', array_map(
            static fn (string $key, int $value): string => $key . '=' . $value,
            array_keys($run),
            array_values($run)
        )));

        return $run['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
