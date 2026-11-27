<?php

declare(strict_types=1);

namespace App\Tests\Feature\Admin;

use App\Database\UtcMySqlConnection;
use App\Services\AdminMovieService;
use App\Services\MovieException;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\VerifyDatabaseIdentity;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * AdminMovieService trên connection Laravel (P6 T6, r2 A3/A6/B1/C1/C4): transaction do service sở hữu,
 * thứ tự câu lệnh, token `updated_at` và trạng thái connection sau mọi đường lỗi.
 * Connection dựng thẳng trên FaultInjectingPdo (ghi log SQL, tiêm lỗi); fixture commit thật, dọn theo id.
 */
final class AdminMovieServiceTransactionTest extends TestCase
{
    private const SET_RC = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';

    private PDO $fixturePdo;
    private FaultInjectingPdo $pdo;
    private UtcMySqlConnection $connection;
    /** @var list<PDO> */
    private array $reconnected = [];
    /** @var list<int> */
    private array $movieIds = [];

    protected function setUp(): void
    {
        $this->fixturePdo = self::plainPdo();
        VerifyDatabaseIdentity::assert($this->fixturePdo);
        $this->pdo = new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
        $this->connection = new UtcMySqlConnection($this->pdo, 'cinema_booking_test', '', ['driver' => 'mysql', 'name' => 'p6-movie-test']);
        $this->connection->setReconnector(function (UtcMySqlConnection $connection): void {
            $fresh = self::plainPdo();
            $this->reconnected[] = $fresh;
            $connection->setPdo($fresh);
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->movieIds as $id) {
            $this->fixturePdo->prepare('DELETE FROM movies WHERE id = ?')->execute([$id]);
        }
    }

    public function test_lock_statements_keep_order_and_run_read_committed(): void
    {
        $movieId = $this->insertMovie();
        $service = new AdminMovieService($this->connection);

        $service->update($movieId, '2030-01-02 03:04:05.654321', $this->fields(['title' => 'Đổi tên']));
        $this->assertEvents([
            self::SET_RC, 'BEGIN',
            '/\Aselect `id`, `slug`.* from `movies` where `id` = \? limit 1 for update\z/',
            '/\Aupdate `movies` set `title` = \?.*`updated_at` = COALESCE\(GREATEST\(.* where `id` = \? and `updated_at` <=> \? and `status` <> \?\z/',
            '/\Aselect `id`, `slug`.* for update\z/',
            'COMMIT',
        ]);

        $token = $this->tokenOf($movieId);
        $this->pdoReset();
        (new AdminMovieService($this->connection))->archive($movieId, $token);
        $this->assertEvents([
            self::SET_RC, 'BEGIN',
            '/\Aselect `id`, `slug`.* from `movies` where `id` = \? limit 1 for update\z/',
            '/\Aselect COALESCE\(SUM\(status = \?\), 0\) AS draft_count.* from `showtimes` where `movie_id` = \? and `status` in \(\?, \?\)( limit 1)?\z/',
            '/\Aupdate `movies` set `status` = \?, `updated_at` = COALESCE/',
            '/ for update\z/',
            'COMMIT',
        ]);

        $this->pdoReset();
        $created = (new AdminMovieService($this->connection))->create($this->fields());
        $this->movieIds[] = $created['movieId'];
        $this->assertEvents([
            self::SET_RC, 'BEGIN',
            '/\Ainsert into `movies` \(`slug`, `title`, .*`created_at`, `updated_at`\) values \(.*UTC_TIMESTAMP\(6\), UTC_TIMESTAMP\(6\)\)\z/',
            '/ for update\z/',
            'COMMIT',
        ]);
        $this->assertSame(0, $this->connection->transactionLevel());
    }

    public function test_write_keeps_updated_at_token_semantics(): void
    {
        $future = $this->insertMovie(['updated_at' => '2099-01-01 00:00:00.000000']);
        $legacy = $this->insertMovie(['updated_at' => null]);
        $service = new AdminMovieService($this->connection);

        $result = $service->update($future, '2099-01-01 00:00:00.000000', $this->fields(['title' => 'Tương lai']));
        $this->assertSame('2099-01-01 00:00:00.000001', $result['updatedAt'], 'Token mới tăng ít nhất 1 µs khi đồng hồ DB lùi.');
        $this->assertSame('2099-01-01 00:00:00.000001', $this->tokenOf($future));

        $result = $service->update($legacy, null, $this->fields(['title' => 'Legacy']));
        $this->assertNotNull($result['updatedAt'], 'Token NULL được nhận và thay bằng giờ DB.');
        $this->assertSame($result['updatedAt'], $this->tokenOf($legacy));

        $this->pdoReset();
        $same = $service->update($future, '2099-01-01 00:00:00.000001', $this->fields(['title' => 'Tương lai']));
        $this->assertSame(AdminMovieService::UNCHANGED, $same['outcome']);
        $this->assertSame('2099-01-01 00:00:00.000001', $this->tokenOf($future), 'No-op không đổi token.');
        $this->assertSame([], preg_grep('/\Aupdate /', $this->pdo->events()), 'No-op không chạy UPDATE.');

        $this->assertReason(MovieException::STALE, fn () => $service->update($future, '2099-01-01 00:00:00.000000', $this->fields()));
        $this->assertSame('Tương lai', $this->titleOf($future));
        $this->assertSame(0, $this->connection->transactionLevel());
    }

    public function test_failed_commit_disconnects_before_session_save(): void
    {
        $movieId = $this->insertMovie();
        $this->pdo->failNextCommit('commit_then_throw');

        $this->assertReason(MovieException::COMMIT_OUTCOME_UNKNOWN, fn () => (new AdminMovieService($this->connection))
            ->update($movieId, '2030-01-02 03:04:05.654321', $this->fields(['title' => 'Mất ACK'])));
        $this->assertDisconnected();
        $this->assertSame('Mất ACK', $this->titleOf($movieId), 'Commit thật đã ghi.');

        // Câu ghi kế tiếp (như session) đi trên kết nối mới, ngoài transaction.
        $this->connection->table('movies')->where('id', $movieId)->update(['age_rating' => 'P']);
        $this->assertCount(1, $this->reconnected);
        $this->assertFalse($this->reconnected[0]->inTransaction());
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertSame('P', $this->rowOf($movieId)['age_rating']);
    }

    public function test_failed_commit_without_writes_is_close_failed(): void
    {
        $movieId = $this->insertMovie(['status' => 'archived']);
        $this->pdo->failNextCommit('rollback_then_throw');

        $this->assertReason(MovieException::TRANSACTION_CLOSE_FAILED, fn () => (new AdminMovieService($this->connection))
            ->archive($movieId, '2030-01-02 03:04:05.654321'));
        $this->assertDisconnected();
    }

    public function test_server_rollback_stops_dml_and_returns_level_zero(): void
    {
        $movieId = $this->insertMovie();
        $this->pdo->failExecute('/\Aupdate `movies`/', 1, 1213, serverRollback: true);

        try {
            (new AdminMovieService($this->connection))->update($movieId, '2030-01-02 03:04:05.654321', $this->fields(['title' => 'Deadlock']));
            $this->fail('Deadlock phải nổi lên.');
        } catch (PDOException $e) {
            $this->assertNotInstanceOf(MovieException::class, $e);
            $this->assertSame(1213, (int) ($e->errorInfo[1] ?? 0));
        }

        $events = $this->pdo->events();
        $this->assertMatchesRegularExpression('/\Aupdate `movies`/', (string) end($events), 'Không có lệnh nào sau DML lỗi.');
        $this->assertSame(0, $this->pdo->rollbackCallCount(), 'DB đã tự rollback: không gọi rollback trên PDO.');
        $this->assertDisconnected();
        $this->assertSame(1, $this->pdo->executeCount('/\Aupdate `movies`/'));
        $this->assertNotSame('Deadlock', $this->titleOf($movieId));
    }

    public function test_rollback_failure_reports_and_disconnects(): void
    {
        $movieId = $this->insertMovie();
        $this->pdo->failNextRollback();

        $this->assertReason(MovieException::ROLLBACK_FAILED, fn () => (new AdminMovieService($this->connection))
            ->update($movieId, '2000-01-01 00:00:00.000000', $this->fields()));
        $this->assertDisconnected();
        $this->assertSame(1, $this->pdo->rollbackCallCount());
    }

    public function test_begin_reconnected_to_other_pdo_is_rejected(): void
    {
        $movieId = $this->insertMovie();
        $this->pdo->failNextBegin('MySQL server has gone away', 2006);

        $this->assertReason(MovieException::TRANSACTION_BEGIN_FAILED, fn () => (new AdminMovieService($this->connection))
            ->update($movieId, '2030-01-02 03:04:05.654321', $this->fields(['title' => 'Nối lại'])));

        $this->assertCount(1, $this->reconnected, 'Laravel đã tự nối lại trong lúc BEGIN.');
        $this->assertFalse($this->reconnected[0]->inTransaction(), 'BEGIN trên PDO mới đã được đóng.');
        $this->assertDisconnected();
        $this->assertSame([self::SET_RC, 'BEGIN'], $this->pdo->events(), 'Không DML sau BEGIN lệch PDO.');
        $this->assertNotSame('Nối lại', $this->titleOf($movieId));
    }

    public function test_caller_transaction_is_rejected_on_laravel_and_pdo_level(): void
    {
        $movieId = $this->insertMovie();
        $service = new AdminMovieService($this->connection);

        $this->connection->beginTransaction();
        try {
            $this->assertReason(MovieException::CALLER_TRANSACTION, fn () => $service->archive($movieId, '2030-01-02 03:04:05.654321'));
            $this->assertSame(1, $this->connection->transactionLevel(), 'Transaction của caller giữ nguyên.');
        } finally {
            $this->connection->rollBack();
        }

        $this->pdo->beginTransaction();
        try {
            $this->assertReason(MovieException::CALLER_TRANSACTION, fn () => $service->archive($movieId, '2030-01-02 03:04:05.654321'));
        } finally {
            $this->pdo->rollBack();
        }

        $this->assertSame(0, $this->pdo->executeCount('/\A(update|insert)/'));
        $this->assertSame('published', $this->rowOf($movieId)['status']);
    }

    // ==============================================================

    private function assertReason(string $reason, callable $call): void
    {
        try {
            $call();
            $this->fail("Cần MovieException {$reason}.");
        } catch (MovieException $e) {
            $this->assertSame($reason, $e->reason(), $e->getMessage());
        }
    }

    private function assertDisconnected(): void
    {
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertNull($this->connection->getRawPdo(), 'Connection phải bị ngắt.');
        $this->assertFalse($this->pdo->inTransaction());
    }

    /** @param list<string> $expected chuỗi đúng nguyên văn hoặc regex `/…/` */
    private function assertEvents(array $expected): void
    {
        $events = $this->pdo->events();
        $this->assertCount(count($expected), $events, implode("\n", $events));
        foreach ($expected as $index => $pattern) {
            if ($pattern[0] === '/') {
                $this->assertMatchesRegularExpression($pattern, $events[$index]);
            } else {
                $this->assertSame($pattern, $events[$index]);
            }
        }
    }

    /** Bắt đầu đếm event lại từ đầu bằng PDO mới cùng loại (connection chưa ngắt). */
    private function pdoReset(): void
    {
        $this->pdo = new FaultInjectingPdo(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'));
        $this->connection->setPdo($this->pdo);
    }

    /** @param array<string,string> $overrides */
    private function fields(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Phim fixture',
            'original_title' => 'Fixture Original',
            'overview' => 'Tóm tắt',
            'duration_minutes' => '118',
            'release_date' => '2031-04-05',
            'age_rating' => 'T13',
            'poster_path' => '/assets/img/fixture.jpg',
            'status' => 'published',
        ], $overrides);
    }

    /** @param array<string,mixed> $overrides */
    private function insertMovie(array $overrides = []): int
    {
        $row = array_merge([
            'slug' => 'p6-movie-tx-' . bin2hex(random_bytes(6)),
            'title' => 'Phim fixture',
            'original_title' => 'Fixture Original',
            'overview' => 'Tóm tắt',
            'duration_minutes' => 118,
            'release_date' => '2031-04-05',
            'age_rating' => 'T13',
            'poster_path' => '/assets/img/fixture.jpg',
            'status' => 'published',
            'created_at' => '2030-01-01 00:00:00.000001',
            'updated_at' => '2030-01-02 03:04:05.654321',
        ], $overrides);
        $columns = array_keys($row);
        $this->fixturePdo->prepare(
            'INSERT INTO movies (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
        )->execute(array_values($row));
        $id = (int) $this->fixturePdo->lastInsertId();
        $this->movieIds[] = $id;

        return $id;
    }

    /** @return array<string,mixed> */
    private function rowOf(int $movieId): array
    {
        $statement = $this->fixturePdo->prepare('SELECT title, age_rating, status, updated_at FROM movies WHERE id = ?');
        $statement->execute([$movieId]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function titleOf(int $movieId): string
    {
        return (string) $this->rowOf($movieId)['title'];
    }

    private function tokenOf(int $movieId): ?string
    {
        $value = $this->rowOf($movieId)['updated_at'];

        return $value === null ? null : (string) $value;
    }

    private static function dsn(): string
    {
        return sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT'));
    }

    private static function plainPdo(): PDO
    {
        return new PDO(self::dsn(), (string) getenv('CINEMA_DB_USER'), (string) getenv('CINEMA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
