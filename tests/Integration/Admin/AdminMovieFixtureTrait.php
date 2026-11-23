<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Fixture dùng chung cho các test API/trang quản trị phim trên DB verify.
 *
 * Protocol theo AdminShowtimeUpdateTest: guard env + identity (UUID) trước mọi DML, advisory
 * lock `cinema_booking_test:fixture-dml` giữ trên chính connection fixture tới cuối tearDown,
 * baseline toàn row chụp sau khi có lock, mọi row tạo ra được track theo đúng ID và xoá theo
 * thứ tự FK. Cleanup không chắc chắn ⇒ không DELETE, giữ lock và báo lỗi (fail-closed).
 * Không giả định DB rỗng.
 */
trait AdminMovieFixtureTrait
{
    use AuthFixtureTrait;

    /** Bảng nghiệp vụ so toàn row ở baseline, khóa sắp xếp là PK. */
    private static array $movieBusinessTables = [
        'cinemas' => 'id',
        'rooms' => 'id',
        'seat_types' => 'id',
        'seats' => 'id',
        'movies' => 'id',
        'showtimes' => 'id',
        'price_rules' => 'id',
        'showtime_seats' => 'showtime_id, seat_id',
        'seat_holds' => 'id',
        'bookings' => 'id',
        'booking_items' => 'id',
    ];

    private static array $movieAuthTables = [
        'users' => 'id',
        'user_roles' => 'user_id, role_id',
        'user_sessions' => 'id',
    ];

    /** Thứ tự xoá theo FK (con trước cha). */
    private static array $movieCleanupOrder = [
        'showtime_seats', 'showtimes', 'price_rules', 'seats', 'seat_types', 'rooms', 'movies', 'cinemas',
    ];

    private Database $database;
    /** @var array<string,mixed> */
    private array $appConfig;
    /** @var array<string,list<int>> */
    private array $ids = [];
    /** @var array<string,list<array<string,mixed>>> */
    private array $baseline = [];
    private bool $lockHeld = false;
    private bool $identityVerified = false;
    /** Khác null ⇒ không còn an toàn để chạy DML cleanup trên connection này. */
    private ?string $cleanupBlocked = null;

    private function movieFixtureSetUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        $this->acquireFixtureLock();
        $this->assertNoForeignActiveSessions();
        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        $this->baseline = $this->rowsOf(self::$movieBusinessTables + self::$movieAuthTables);
        $this->identityVerified = true;
    }

    private function movieFixtureTearDown(string $label): void
    {
        if (!$this->lockHeld) {
            return;
        }

        $errors = [];
        $blocked = $this->cleanupBlocked;
        if ($blocked !== null) {
            $errors[] = 'BLOCKED: ' . $blocked . ' (đã bỏ qua auth cleanup, fixture DELETE và baseline)';
        } else {
            try {
                $pdo = $this->authPdo();
                if ($pdo->inTransaction() && $pdo->rollBack() !== true) {
                    throw new RuntimeException('rollBack() trả về false.');
                }
                if ($pdo->inTransaction()) {
                    throw new RuntimeException('Transaction vẫn mở sau rollBack().');
                }
            } catch (Throwable $e) {
                $blocked = 'rollback: ' . get_class($e) . ': ' . $e->getMessage();
                $errors[] = $blocked . ' (đã bỏ qua auth cleanup, fixture DELETE và baseline)';
            }
        }

        if ($blocked === null && $this->identityVerified) {
            $stages = ['auth' => fn () => $this->cleanupTracked()];
            foreach (self::$movieCleanupOrder as $table) {
                $stages[$table] = fn () => $this->deleteTracked($table);
            }
            $stages['baseline'] = fn () => $this->assertSame(
                $this->baseline,
                $this->rowsOf(self::$movieBusinessTables + self::$movieAuthTables),
                'Cleanup phải giữ nguyên toàn bộ row có sẵn.'
            );
            foreach ($stages as $name => $stage) {
                try {
                    $stage();
                } catch (Throwable $e) {
                    $errors[] = $name . ': ' . get_class($e) . ': ' . $e->getMessage();
                }
            }
        }

        if ($blocked === null && $errors === []) {
            try {
                $this->releaseFixtureLock();
            } catch (Throwable $e) {
                $errors[] = 'release lock: ' . get_class($e) . ': ' . $e->getMessage();
            }
        } else {
            $errors[] = 'Giữ advisory lock tới khi connection đóng vì cleanup bị chặn hoặc chưa xác nhận sạch.';
        }

        if ($errors !== []) {
            $message = 'Cleanup chưa hoàn tất: ' . implode(' | ', $errors);
            error_log('[' . $label . '] ' . $message);
            $this->fail($message);
        }
    }

    // ==============================================================
    // Fixture
    // ==============================================================

    /** Track id vừa INSERT trên connection fixture. */
    private function trackId(string $table, ?int $id = null): int
    {
        $id ??= (int) $this->authPdo()->lastInsertId();
        $this->assertGreaterThan(0, $id);
        $this->ids[$table][] = $id;
        return $id;
    }

    /**
     * Phim chèn thẳng, đủ cột (kể cả cột ngoài form) để kiểm bảo toàn.
     *
     * @param array<string,mixed> $overrides
     */
    private function insertMovie(array $overrides = []): int
    {
        $tag = bin2hex(random_bytes(6));
        $row = array_merge([
            'tmdb_id' => random_int(1_900_000_000, 2_147_483_647),
            'slug' => 'admin-movie-fx-' . $tag,
            'title' => 'Phim fixture ' . $tag,
            'original_title' => 'Fixture Original',
            'overview' => "Dòng 1\nDòng 2",
            'duration_minutes' => 118,
            'release_date' => '2031-04-05',
            'age_rating' => 'T13',
            'poster_path' => '/assets/img/fixture-' . $tag . '.jpg',
            'backdrop_path' => '/backdrop/' . $tag . '.jpg',
            'trailer_key' => 'trailer-' . $tag,
            'metadata_locale' => 'vi-VN',
            'metadata_synced_at' => '2030-01-02 03:04:05.123456',
            'status' => 'published',
            'created_at' => '2030-01-01 00:00:00.000001',
            'updated_at' => '2030-01-02 03:04:05.654321',
        ], $overrides);

        $columns = array_keys($row);
        $this->authPdo()->prepare(
            'INSERT INTO movies (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        )->execute(array_values($row));

        return $this->trackId('movies');
    }

    /** @return array{cinemaId:int,roomId:int} */
    private function insertCinemaRoom(): array
    {
        $tag = bin2hex(random_bytes(6));
        $this->authPdo()->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['adm-mv-c-' . $tag, 'Admin Movie Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->trackId('cinemas');

        $this->authPdo()->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, 'adm-mv-r-' . $tag, 'Room ' . $tag]);
        $roomId = $this->trackId('rooms');

        return compact('cinemaId', 'roomId');
    }

    /** Suất 120 phút với snapshot riêng (khác title/duration phim) để kiểm không bị viết lại. */
    private function insertShowtime(int $roomId, int $movieId, string $status, int $daysAhead = 3): int
    {
        $startsAt = $this->dbNow()->modify("+{$daysAhead} days");
        $endsAt = $startsAt->modify('+2 hours');
        $this->authPdo()->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, 1, "2D", "vi", ?, ?, ?)'
        )->execute([
            $movieId,
            $roomId,
            $this->at($startsAt),
            $this->at($endsAt),
            $this->at($endsAt->modify('+15 minutes')),
            $this->at($startsAt->modify('-2 days')),
            $this->at($startsAt->modify('-1 hour')),
            'Snapshot ' . bin2hex(random_bytes(4)),
            $status,
            '2030-02-01 00:00:00.000001',
            '2030-02-01 00:00:00.000002',
        ]);

        return $this->trackId('showtimes');
    }

    /** Một ghế + một dòng inventory cho suất (dữ liệu snapshot riêng của suất). */
    private function insertInventory(int $showtimeId, int $roomId): void
    {
        $tag = bin2hex(random_bytes(5));
        $this->authPdo()->prepare('INSERT INTO seat_types (code, name, is_active) VALUES (?, ?, 1)')
            ->execute(['adm-mv-st-' . $tag, 'Ghế fixture']);
        $seatTypeId = $this->trackId('seat_types');
        $this->authPdo()->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, is_active)
             VALUES (?, ?, ?, ?, 1, 1, 1)'
        )->execute([$roomId, $seatTypeId, 'A1', 'A']);
        $seatId = $this->trackId('seats');
        $this->authPdo()->prepare(
            "INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id,
                    seat_code_snapshot, row_label_snapshot, col_index_snapshot, row_index_snapshot,
                    seat_type_snapshot, price_vnd, status)
             VALUES (?, ?, ?, ?, 'A1', 'A', 1, 1, 'Ghế fixture', 75000, 'available')"
        )->execute([$showtimeId, $seatId, $roomId, $seatTypeId]);
        // showtime_seats có PK ghép: dọn theo showtime_id.
        $this->ids['showtime_seats'][] = $showtimeId;
    }

    private function deleteTracked(string $table): void
    {
        $this->deleteOwned($table, $this->ids[$table] ?? []);
    }

    /**
     * Primitive xoá theo đúng id đã track (teardown dùng chính hàm này). Id chưa track bị từ chối;
     * xoá xong thì gỡ khỏi tracking để teardown không xử lý lặp.
     *
     * @param list<int> $ids
     */
    private function deleteOwned(string $table, array $ids): void
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        $this->assertContains($table, self::$movieCleanupOrder);
        $this->assertSame([], array_values(array_diff($ids, $this->ids[$table] ?? [])), "Chỉ xoá id đã track của {$table}.");
        $column = $table === 'showtime_seats' ? 'showtime_id' : 'id';
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->authPdo()->prepare("DELETE FROM {$table} WHERE {$column} IN ({$placeholders})");
        $statement->execute($ids);
        if ($table !== 'showtime_seats') {
            $this->assertSame(count($ids), $statement->rowCount(), "Chỉ xóa đúng ID fixture của {$table}.");
        }
        $this->ids[$table] = array_values(array_diff($this->ids[$table] ?? [], $ids));
    }

    // ==============================================================
    // HTTP qua route thật
    // ==============================================================

    /** @return array{secret:string,token:string} */
    private function authenticatedFixture(string $roleCode): array
    {
        // Transaction để tearDown rollback phần đã ghi nếu seed lỗi giữa chừng; track trước commit.
        $pdo = $this->authPdo();
        $pdo->beginTransaction();
        $userId = $this->seedUserFixture(
            'admin-movie-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);
        if ($pdo->commit() !== true) {
            throw new RuntimeException('commit() trả về false khi seed user fixture.');
        }
        $context = new AppContext($this->appConfig, $this->database);
        $session = $context->sessionManager->createSession($userId, Request::forTest('GET', '/admin/movies'));
        $this->trackSessionId($session['id']);

        return [
            'secret' => $session['secret'],
            'token' => $context->csrf->getOrCreateToken($session['id']),
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array{secret:string,token:string}|null $auth
     */
    private function post(string $path, array $payload, ?array $auth, ?string $csrf = null): Request
    {
        $post = $payload;
        if ($auth !== null && $csrf !== '') {
            $post += ['_csrf_token' => $csrf ?? $auth['token']];
        }

        return Request::forTest(
            'POST',
            $path,
            post: $post,
            cookies: $auth === null ? [] : ['cinema_session' => $auth['secret']]
        );
    }

    /**
     * @param array<string,mixed> $query
     * @param array{secret:string,token:string}|null $auth
     */
    private function get(string $path, array $query, ?array $auth): Request
    {
        return Request::forTest(
            'GET',
            $path,
            query: $query,
            cookies: $auth === null ? [] : ['cinema_session' => $auth['secret']]
        );
    }

    private function dispatch(Request $request, ?Database $database = null): Response
    {
        $context = new AppContext($this->appConfig, $database ?? $this->database);
        $router = new Router();
        $registerRoutes = require dirname(__DIR__, 3) . '/routes/legacy.php';
        $registerRoutes($router, $context);
        $response = $router->dispatch($request);
        $this->assertInstanceOf(Response::class, $response);

        return $context->attachSessionCookie($response);
    }

    /** @return array<string,mixed> */
    private function jsonBody(Response $response): array
    {
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $expected */
    private function assertJsonResponse(Response $response, int $status, array $expected): void
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame($expected, $this->jsonBody($response));
    }

    // ==============================================================
    // Đọc DB
    // ==============================================================

    /** @return array<string,mixed> Toàn row phim, kể cả cột không trả qua API. */
    private function movieRow(int $movieId): array
    {
        $statement = $this->authPdo()->prepare('SELECT * FROM movies WHERE id = ?');
        $statement->execute([$movieId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "Phim {$movieId} phải tồn tại.");
        return $row;
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function businessRows(): array
    {
        return $this->rowsOf(self::$movieBusinessTables);
    }

    /**
     * @param array<string,string> $tables
     * @return array<string,list<array<string,mixed>>>
     */
    private function rowsOf(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table => $orderBy) {
            $rows[$table] = $this->authPdo()
                ->query("SELECT * FROM {$table} ORDER BY {$orderBy}")
                ->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    private function dbNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            (string) $this->authPdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),
            new DateTimeZone('UTC')
        );
    }

    private function at(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** `Y-m-d H:i:s.u` (DB) → token API `Y-m-d\TH:i:s.u\Z`. */
    private function apiToken(?string $databaseValue): string
    {
        return $databaseValue === null ? '' : str_replace(' ', 'T', $databaseValue) . 'Z';
    }

    private function databaseDsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }

    // ==============================================================
    // Advisory lock
    // ==============================================================

    private function acquireFixtureLock(): void
    {
        $statement = $this->authPdo()->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute(['cinema_booking_test:fixture-dml', 10]);
        $acquired = $statement->fetchColumn();
        if ($acquired === null || (string) $acquired !== '1') {
            $this->fail('BLOCKED: không lấy được advisory lock cinema_booking_test:fixture-dml (GET_LOCK = '
                . var_export($acquired, true) . ').');
        }
        $this->lockHeld = true;
        $this->assertFixtureLockHeld();
    }

    private function assertFixtureLockHeld(): void
    {
        $statement = $this->authPdo()->prepare('SELECT IS_USED_LOCK(?) AS holder, CONNECTION_ID() AS me');
        $statement->execute(['cinema_booking_test:fixture-dml']);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['holder'] === null || (string) $row['holder'] !== (string) $row['me']) {
            throw new RuntimeException('Advisory lock fixture-dml không do connection DML của test giữ.');
        }
    }

    private function releaseFixtureLock(): void
    {
        $this->assertFixtureLockHeld();
        $statement = $this->authPdo()->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute(['cinema_booking_test:fixture-dml']);
        $released = $statement->fetchColumn();
        if ($released === null || (string) $released !== '1') {
            throw new RuntimeException('RELEASE_LOCK = ' . var_export($released, true) . '.');
        }
        $check = $this->authPdo()->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        $check->execute(['cinema_booking_test:fixture-dml']);
        $stillMine = $check->fetchColumn();
        if ($stillMine !== null && (string) $stillMine !== '0') {
            throw new RuntimeException('Connection vẫn giữ advisory lock sau RELEASE_LOCK.');
        }
        $this->lockHeld = false;
    }

    /**
     * Pha DML trên PDO phụ (seam lỗi): kiểm lock coordinator ngay trước và sau pha; không xác minh
     * được ⇒ chặn cleanup, không reconnect.
     *
     * @template T
     * @param callable(): T $phase
     * @return T
     */
    private function withCoordinatorLock(callable $phase): mixed
    {
        try {
            $this->assertFixtureLockHeld();
        } catch (Throwable $e) {
            $this->cleanupBlocked = 'coordinator lock không xác minh được trước pha DML phụ: ' . $e->getMessage();
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }

        try {
            $result = $phase();
        } finally {
            try {
                $this->assertFixtureLockHeld();
            } catch (Throwable $e) {
                $this->cleanupBlocked = 'coordinator lock không xác minh được sau pha DML phụ: ' . $e->getMessage();
            }
        }

        if ($this->cleanupBlocked !== null) {
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }
        return $result;
    }

    /** Session Sleep có thể là connection còn mở của test trước trong cùng tiến trình nên không tính. */
    private function assertNoForeignActiveSessions(): void
    {
        $statement = $this->authPdo()->prepare(
            "SELECT ID, COMMAND, STATE FROM information_schema.PROCESSLIST
             WHERE ID <> CONNECTION_ID() AND DB = ? AND COMMAND NOT IN ('Sleep', 'Daemon')"
        );
        $statement->execute(['cinema_booking_test']);
        $active = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($active !== []) {
            $this->fail('BLOCKED: có session khác đang chạy lệnh trên cinema_booking_test: '
                . json_encode($active, JSON_UNESCAPED_UNICODE));
        }
    }
}
