<?php

declare(strict_types=1);

/**
 * Worker CLI: một POST (mặc định `/api/bookings`) qua kernel Laravel thật trong process riêng — KHÔNG phải code
 * production. Dùng cho race hai request cùng Idempotency-Key; chỉ chạy trên DB test của stack verify.
 *
 *   php tests/Support/booking_http_worker.php <cookie> <csrf> <key> <hold_code> <ready> <result> [<path> <post JSON>]
 * `ready` ghi connection id trước khi xử lý; `result` ghi {status, replayed, body, gateway_calls}.
 */

use App\Support\ExceptionSummary;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Tests\Support\CountingGateway;
use App\Tests\Support\VerifyDatabaseIdentity;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require __DIR__ . '/../../vendor/autoload.php';

[, $cookie, $token, $key, $holdCode, $readyFile, $resultFile, $path, $post] = $argv + array_fill(0, 9, null);

if ($resultFile === null || getenv('CINEMA_VERIFY_STACK') !== '1' || getenv('CINEMA_DB_NAME') !== 'cinema_booking_test') {
    fwrite(STDERR, "thiếu tham số hoặc sai môi trường\n");
    exit(2);
}

try {
    $app = require __DIR__ . '/../../bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    // Đếm lời gọi cổng thanh toán của process này khi test yêu cầu.
    $gateway = null;
    if (getenv('CINEMA_TEST_COUNT_GATEWAY') === '1') {
        $payment = (array) config('cinema.app.payment');
        $gateway = new CountingGateway((string) $payment['fake']['secret']);
        $app->bind(PaymentGatewayRegistry::class, static fn (): PaymentGatewayRegistry => PaymentGatewayRegistry::fromConfig(
            $payment,
            (string) config('cinema.app.app_env'),
            ['fake' => $gateway]
        ));
    }
    // Không để dọn phiên theo xác suất xóa hàng ngoài fixture.
    $app['config']->set('session.lottery', [0, 100]);
    // Bucket rate limit ghi vào `cache`: dùng prefix của ca để test dọn được (M8a review).
    $cachePrefix = getenv('CINEMA_TEST_CACHE_PREFIX');
    if (!is_string($cachePrefix) || $cachePrefix === '') {
        throw new RuntimeException('thiếu CINEMA_TEST_CACHE_PREFIX');
    }
    $app['config']->set('cache.prefix', $cachePrefix);
    // Cấu hình Laravel có thể trỏ nơi khác env (cache cấu hình): kiểm trên đúng PDO sẽ ghi.
    VerifyDatabaseIdentity::assert($app['db']->connection()->getPdo());
    $connectionId = (int) $app['db']->connection()->selectOne('SELECT CONNECTION_ID() AS id')->id;
    file_put_contents((string) $readyFile, json_encode(['connection_id' => $connectionId]));

    $request = Request::create(
        $path ?? '/api/bookings',
        'POST',
        $post === null
            ? ['hold_code' => (string) $holdCode, 'contact' => ['name' => 'Khách race', 'email' => 'race@example.com']]
            : json_decode((string) $post, true, 8, JSON_THROW_ON_ERROR),
        ['cinema_session' => (string) $cookie],
        [],
        ['HTTP_X_CSRF_TOKEN' => (string) $token, 'HTTP_IDEMPOTENCY_KEY' => (string) $key]
    );
    $response = $kernel->handle($request);
    file_put_contents((string) $resultFile, json_encode([
        'status' => $response->getStatusCode(),
        'replayed' => $response->headers->get('Idempotent-Replayed'),
        'body' => json_decode((string) $response->getContent(), true),
        'gateway_calls' => $gateway?->createCalls,
    ]));
    $kernel->terminate($request, $response);
    exit(0);
} catch (Throwable $e) {
    file_put_contents((string) $resultFile, json_encode(['status' => 0, 'error' => ExceptionSummary::of($e)]));
    exit(1);
}
