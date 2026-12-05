<?php

declare(strict_types=1);

/**
 * Worker CLI cho race nhập cùng một phim TMDB (M6 T02) — KHÔNG phải code production. TMDB giả; xem trước xong thì
 * báo connection id, chờ barrier, rồi xác nhận nhập phim mới.
 *
 *   php tests/Support/tmdb_import_worker.php <dsn> <user> <tmdb_id> <barrier> <ready> <result>
 * Password đọc từ env CINEMA_DB_PASSWORD, không qua argv.
 */

use App\Services\Admin\AdminWriteException;
use App\Services\Catalog\CatalogImportService;
use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbImageConfig;
use App\Services\Tmdb\TmdbMovieReader;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\TmdbFake;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;

require __DIR__ . '/../../vendor/autoload.php';

[, $dsn, $user, $tmdbId, $barrier, $ready, $result] = $argv + array_fill(0, 7, null);

if ($result === null) {
    fwrite(STDERR, "thiếu tham số\n");
    exit(2);
}

try {
    $pdo = new PDO(
        (string) $dsn,
        (string) $user,
        (string) (getenv('CINEMA_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $http = new Factory();
    $document = ['title' => 'Phim TMDB đua ' . $tmdbId, 'genres' => []] + TmdbFake::fullMovie((int) $tmdbId);
    $tmdb = TmdbFake::attach($http);
    $tmdb->movie((int) $tmdbId, $document);
    $tmdb->movie((int) $tmdbId, $document, 'en-US');
    $cache = new Repository(new ArrayStore());
    $client = new TmdbClient('fixture-token', $http);
    $service = new CatalogImportService(LaravelConnection::on($pdo), new TmdbMovieReader(
        $client,
        new TmdbImageConfig($client, $cache, 500, 1280),
        $cache,
        'vi-VN',
        'en-US'
    ));
    $fingerprint = $service->preview((int) $tmdbId)['tmdb']['fingerprint'];
    file_put_contents((string) $ready, json_encode([
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
    ]));
    $deadline = microtime(true) + 30.0;
    while (@file_get_contents((string) $barrier) !== 'go') {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('barrier timeout');
        }
        usleep(500);
        clearstatcache(true, (string) $barrier);
    }
    try {
        $outcome = $service->import((int) $tmdbId, $fingerprint, null, null, null)['outcome'];
    } catch (AdminWriteException $e) {
        $outcome = $e->reason();
    }
    file_put_contents((string) $result, json_encode(['outcome' => $outcome]));
    exit(0);
} catch (Throwable $e) {
    file_put_contents((string) $result, json_encode(['outcome' => 'worker_error', 'error' => get_class($e)]));
    exit(1);
}
