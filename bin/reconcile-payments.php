<?php

declare(strict_types=1);

/** Job đối soát từ DB, không mở HTTP endpoint hoặc tạo attempt mới; chỉ xuất bộ đếm. */
use App\Database\PdoConnection;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReconciler;
use App\Services\Payment\PaymentService;

require __DIR__ . '/../vendor/autoload.php';

$options = ['limit' => 20, 'budget' => 20];
$seen = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/\A--(limit|budget)=([1-9][0-9]?)\z/D', $arg, $match) !== 1
        || (int) $match[2] > 20 || isset($seen[$match[1]])) {
        fwrite(STDERR, "[reconcile-payments] Dùng --limit=1..20 --budget=1..20.\n");
        exit(2);
    }
    $seen[$match[1]] = true;
    $options[$match[1]] = (int) $match[2];
}
try {
    $config = require __DIR__ . '/../config/cinema/app.php';
    // shortcut: không boot Laravel để kịp hạn của scheduler, thành lệnh artisan ở P10.
    $connection = PdoConnection::reconnecting(require __DIR__ . '/../config/cinema/database.php');
    $registry = PaymentGatewayRegistry::fromConfig($config['payment'], $config['app_env']);
    $vault = TokenVault::fromKeySpec($config['app_keys']);
    $service = new PaymentService($connection, $registry, $vault);
    $run = (new PaymentReconciler($connection, $registry, $service))->run($options['limit'], $options['budget']);
    echo implode(' ', array_map(static fn (string $key, int $value): string => $key . '=' . $value,
        array_keys($run), array_values($run))) . "\n";
    exit($run['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '[reconcile-payments] Lỗi đối soát: ' . get_class($e) . "\n");
    exit(1);
}
