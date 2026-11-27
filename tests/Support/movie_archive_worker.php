<?php

declare(strict_types=1);

/**
 * Worker CLI cho race lưu trữ phim ↔ tạo/publish suất (và tạo phim trùng slug).
 *
 * Mỗi process dùng một connection MySQL riêng, ghi connection id vào ready file rồi chờ
 * barrier. Coordinator giữ khóa record trước khi mở barrier nên có thể quan sát worker
 * đang chờ đúng record đó trước khi nhả khóa. Mật khẩu chỉ đi qua env `CINEMA_DB_PASSWORD`.
 *
 * argv: dsn user role params_json barrier_file ready_file result_file
 */

use App\Core\Database;
use App\Database\UtcMySqlConnection;
use App\Services\AdminMovieService;
use App\Services\CreateShowtimeException;
use App\Services\MovieException;
use App\Services\PublishException;
use App\Services\ShowtimeCreator;
use App\Services\ShowtimePublisher;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $role, $paramsJson, $barrierFile, $readyFile, $resultFile] = $argv + array_fill(0, 8, null);

$write = static function (array $result) use ($resultFile): void {
    file_put_contents((string) $resultFile, json_encode($result));
};

foreach ([$dsn, $user, $role, $paramsJson, $barrierFile, $readyFile, $resultFile] as $argument) {
    if ($argument === null) {
        $write(['outcome' => 'worker_arg_error']);
        exit(2);
    }
}

try {
    $params = json_decode((string) $paramsJson, true, 8, JSON_THROW_ON_ERROR);
    $pdo = new PDO(
        $dsn,
        $user,
        (string) (getenv('CINEMA_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $database = new Database(null, $pdo);
    // Service phim và Creator chạy trên connection Laravel (P6 T6, T8); Publisher còn dùng Database tới T9.
    $connection = new UtcMySqlConnection(
        $pdo,
        (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
        '',
        ['driver' => 'mysql', 'name' => 'worker']
    );

    file_put_contents((string) $readyFile, json_encode([
        'role' => $role,
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
    ]));

    $deadline = microtime(true) + 30.0;
    while (true) {
        clearstatcache(true, $barrierFile);
        if (@file_get_contents($barrierFile) === 'go') {
            break;
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException('barrier timeout');
        }
        usleep(500);
    }

    try {
        $result = match ($role) {
            'archive' => (new AdminMovieService($connection))->archive(
                (int) $params['movie_id'],
                $params['expected_updated_at']
            ),
            'create_showtime' => ['outcome' => 'created', 'showtimeId' => (new ShowtimeCreator($connection))->createDraft(
                (int) $params['movie_id'],
                (int) $params['room_id'],
                new DateTimeImmutable($params['starts_at']),
                new DateTimeImmutable($params['sales_open_at']),
                new DateTimeImmutable($params['sales_close_at']),
                '2D',
                'vi',
                15
            )],
            'publish' => (new ShowtimePublisher($database))->publish((int) $params['showtime_id']),
            'create_movie' => (new AdminMovieService($connection))->create($params['fields']),
            default => throw new RuntimeException('unknown worker role'),
        };

        $write(['role' => $role, 'outcome' => $result['outcome']] + array_intersect_key(
            $result,
            array_flip(['showtimeId', 'movieId', 'slug'])
        ));
        exit(0);
    } catch (MovieException|CreateShowtimeException|PublishException $e) {
        // `COMMIT_OUTCOME_UNKNOWN` kèm id ứng viên để coordinator báo đúng tài nguyên có thể còn lại.
        $context = $e->context();
        $write(['role' => $role, 'outcome' => 'exception', 'reason' => $e->reason()] + array_filter([
            'candidateMovieId' => $context['movie_id'] ?? null,
            'candidateShowtimeId' => $context['showtime_id'] ?? null,
        ], static fn (mixed $id): bool => is_int($id)));
        exit(3);
    }
} catch (Throwable $e) {
    $write(['role' => $role, 'outcome' => 'worker_error', 'error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(1);
}
