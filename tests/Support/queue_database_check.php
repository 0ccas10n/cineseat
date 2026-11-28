<?php

declare(strict_types=1);

/**
 * Dựng app như `artisan` rồi kiểm connection của hàng đợi `database` trỏ đúng DB verify — KHÔNG phải code
 * production. Thoát 0 khi đúng.
 */

use App\Support\ExceptionSummary;
use App\Tests\Support\VerifyDatabaseIdentity;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';

if (getenv('CINEMA_VERIFY_STACK') !== '1' || getenv('CINEMA_DB_NAME') !== 'cinema_booking_test') {
    fwrite(STDERR, "sai môi trường\n");
    exit(2);
}

try {
    $app = require __DIR__ . '/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    VerifyDatabaseIdentity::assert($app['queue']->connection('database')->getDatabase()->getPdo());
} catch (Throwable $e) {
    fwrite(STDERR, ExceptionSummary::of($e) . "\n");
    exit(1);
}
