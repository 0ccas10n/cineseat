<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Core\AppContext;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Tests\Integration\Auth\AuthFixtureTrait;
use App\Tests\Support\LegacyHttpDispatch;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Kiểm tra trang quản trị suất chiếu (khung HTML list/detail) và guard HTML `/admin`
 * qua routes thật trên MySQL verify cô lập. Trang chỉ là khung: dữ liệu suất chiếu
 * đi qua API JSON, nên khung không được chứa dữ liệu nghiệp vụ nào.
 */
final class AdminShowtimePageTest extends TestCase
{
    use AuthFixtureTrait;
    use LegacyHttpDispatch;

    /** @var array<int,string> cookie phiên theo visitor id, để đọc token CSRF của phiên */
    private array $sessionCookies = [];

    private const LIST_PATH = '/admin/showtimes';
    private const DETAIL_PATH = '/admin/showtimes/detail';
    private const CREATE_PATH = '/admin/showtimes/create';
    private const SCRIPT_TAG = '<script src="/assets/js/admin-showtimes.js" defer></script>';
    private const XSS_TITLE_PREFIX = '<img src=x onerror=alert(1)>';

    /** Bảng nghiệp vụ so toàn row (kể cả timestamp), khóa sắp xếp là PK/composite PK. */
    private const BUSINESS_TABLES = [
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

    /** Bảng auth chỉ so ở baseline setUp ↔ tearDown: guard được phép làm mới session fixture. */
    private const AUTH_TABLES = [
        'users' => 'id',
        'user_roles' => 'user_id, role_id',
        'user_sessions' => 'id',
    ];

    /**
     * Advisory lock dùng chung cho mọi test fixture-DML trên verify DB này. Chỉ loại trừ
     * lẫn nhau giữa các test cùng protocol; không chặn writer không gọi GET_LOCK.
     */
    private const LOCK_NAME = 'cinema_booking_test:fixture-dml';
    private const LOCK_TIMEOUT_SECONDS = 10;
    private const TEST_SCHEMA = 'cinema_booking_test';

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

    protected function setUp(): void
    {
        $this->assertSame('1', getenv('CINEMA_VERIFY_STACK'));
        $this->assertSame('test', getenv('CINEMA_APP_ENV'));
        $this->assertSame('db', getenv('CINEMA_DB_HOST'));
        $this->assertSame('3306', getenv('CINEMA_DB_PORT'));
        $this->assertSame('cinema_booking_test', getenv('CINEMA_DB_NAME'));

        $this->initAuthPdo();
        $this->assertVerifyDatabaseIdentity();

        // Lock giữ trên CHÍNH connection làm fixture DML, dispatch và cleanup, tới cuối tearDown.
        $this->acquireExclusiveLock();
        $this->assertNoForeignActiveSessions();
        $this->database = new Database(null, $this->authPdo());
        $this->appConfig = require dirname(__DIR__, 3) . '/config/cinema/app.php';
        // Baseline chụp sau khi có lock và trước mọi fixture DML.
        $this->baseline = $this->baselineRows();
        $this->identityVerified = true;
    }

    protected function tearDown(): void
    {
        if (!$this->lockHeld) {
            return;
        }

        $errors = [];
        $blocked = $this->cleanupBlocked;
        if ($blocked !== null) {
            $errors[] = 'BLOCKED: ' . $blocked . ' (đã bỏ qua auth cleanup, fixture DELETE và baseline)';
        } else {
            // DELETE trên transaction chưa xác định có thể mất khi connection đóng, nên chặn mọi stage phía sau.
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
            foreach (['showtimes', 'rooms', 'movies', 'cinemas'] as $table) {
                $stages[$table] = fn () => $this->deleteTracked($table);
            }
            $stages['baseline'] = fn () => $this->assertSame(
                $this->baseline,
                $this->baselineRows(),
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

        // Khi cleanup lỗi, không chủ động nhả advisory lock và tearDown báo thất bại. Lock chỉ còn hiệu lực
        // khi session sở hữu còn sống; điều này không chứng minh DB sạch hoặc runner khác tiếp tục bị cô lập
        // sau khi session đóng.
        if ($blocked === null && $errors === []) {
            try {
                $this->releaseExclusiveLock();
            } catch (Throwable $e) {
                $errors[] = 'release lock: ' . get_class($e) . ': ' . $e->getMessage();
            }
        } else {
            $errors[] = 'Giữ advisory lock tới khi connection đóng vì cleanup bị chặn hoặc chưa xác nhận sạch.';
        }

        if ($errors !== []) {
            $message = 'Cleanup chưa hoàn tất: ' . implode(' | ', $errors);
            // Lỗi của test có thể che lỗi tearDown trong báo cáo PHPUnit, nên ghi log thêm.
            error_log('[AdminShowtimePageTest] ' . $message);
            $this->fail($message);
        }
    }

    // ==============================================================
    // Guard HTML
    // ==============================================================

    /** @param array<string,string> $query */
    #[DataProvider('guardedPathProvider')]
    public function testGuestIsRedirectedToLoginWithoutCaching(string $path, array $query): void
    {
        $sessionsBefore = $this->countSessions();

        $response = $this->dispatchResponse(Request::forTest('GET', $path, query: $query));

        $this->assertRedirectToLogin($response);
        $this->assertSame($sessionsBefore, $this->countSessions(), 'Guard không được tạo guest session.');
    }

    /** @return array<string,array{0:string,1:array<string,string>}> */
    public static function guardedPathProvider(): array
    {
        return [
            'list' => [self::LIST_PATH, []],
            'detail' => [self::DETAIL_PATH, ['showtime_id' => '1']],
            'create' => [self::CREATE_PATH, []],
            'exact /admin' => ['/admin', []],
            'unknown child' => ['/admin/unknown', []],
        ];
    }

    #[DataProvider('unusableSessionProvider')]
    public function testUnusableAdminSessionIsRedirectedToLogin(string $kind): void
    {
        $auth = $this->authenticatedFixture('admin');
        match ($kind) {
            'idle_expired' => $this->authPdo()->prepare('UPDATE user_sessions SET expires_at = ? WHERE id = ?')
                ->execute([$this->dbNow()->modify('-1 second')->format('Y-m-d H:i:s.u'), $auth['sessionId']]),
            'revoked' => $this->assertTrue($this->revokeVisitor($auth['sessionId'])),
            'inactive' => $this->authPdo()->prepare('UPDATE users SET status = ? WHERE id = ?')
                ->execute(['locked', $auth['userId']]),
        };

        $this->assertRedirectToLogin($this->dispatchResponse($this->pageGet(self::LIST_PATH, [], $auth['secret'])));
    }

    /** @return array<string,array{0:string}> */
    public static function unusableSessionProvider(): array
    {
        return [
            'idle expired' => ['idle_expired'],
            'revoked' => ['revoked'],
            'inactive user' => ['inactive'],
        ];
    }

    #[DataProvider('nonAdminRoleProvider')]
    public function testNonAdminGetsForbiddenHtmlWithoutCaching(string $roleCode): void
    {
        $auth = $this->authenticatedFixture($roleCode);

        $response = $this->dispatchResponse($this->pageGet(self::LIST_PATH, [], $auth['secret']));

        $this->assertHtml($response, 403);
        $this->assertStringContainsString('403', $response->getBody());
        $this->assertStringNotContainsString('admin-showtimes.js', $response->getBody());
        $this->assertStringNotContainsString('"ok"', $response->getBody());
    }

    /** @return array<string,array{0:string}> */
    public static function nonAdminRoleProvider(): array
    {
        return [
            'customer' => ['customer'],
            'staff' => ['staff'],
        ];
    }

    public function testAdminPageMutationWithoutCsrfGetsForbiddenHtml(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse(Request::forTest(
            'POST',
            self::LIST_PATH,
            cookies: ['cinema_session' => $auth['secret']]
        ));

        // 403 từ guard (CSRF) chứ không phải 405 của Router: guard chạy trước khớp route.
        $this->assertHtml($response, 403);
    }

    public function testSessionStorageFailureGivesSafeUnavailableHtml(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $fault = new AdminPageProbePdo($this->databaseDsn(), AdminPageProbePdo::FAIL_LOAD_SESSION);

        $response = $this->dispatchResponse(
            $this->pageGet(self::LIST_PATH, [], $auth['secret']),
            new Database(null, $fault)
        );

        $this->assertHtml($response, 503);
        $this->assertSame(1, $fault->loadSessionFailures, 'Fault PDO phải ném đúng tại bước load session.');
        $this->assertStringNotContainsString(AdminPageProbePdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString('user_sessions', $response->getBody());
        $this->assertStringNotContainsString($auth['secret'], $response->getBody());
    }

    public function testAdminPageAuthorizesExactlyOnce(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $counter = new AdminPageProbePdo($this->databaseDsn(), AdminPageProbePdo::COUNT_ONLY);

        // PDO phụ có thể ghi refresh vào session fixture: kiểm lock coordinator trước/sau pha.
        $response = $this->withCoordinatorLock(
            fn (): Response => $this->dispatchResponse(
                $this->pageGet(self::LIST_PATH, [], $auth['secret']),
                new Database(null, $counter)
            )
        );

        $this->assertHtml($response, 200);
        $this->assertSame(1, $counter->roleLookups, 'Một request trang chỉ được kiểm quyền admin một lần.');
    }

    // ==============================================================
    // Khung trang list/detail
    // ==============================================================

    public function testAdminSeesListShellWithoutShowtimeData(): void
    {
        $fixture = $this->makeShowtimeFixture();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse($this->pageGet(self::LIST_PATH, [], $auth['secret']));

        $this->assertHtml($response, 200);
        $body = $response->getBody();
        $this->assertStringContainsString('id="admin-showtimes"', $body);
        $this->assertStringContainsString('data-view="list"', $body);
        $this->assertStringContainsString('data-page="1"', $body);
        $this->assertStringContainsString('data-list-api="/api/admin/showtimes"', $body);
        $this->assertStringContainsString('data-detail-path="/admin/showtimes/detail"', $body);
        $this->assertStringContainsString(
            'data-display-timezone="' . htmlspecialchars((string) $this->appConfig['timezone'], ENT_QUOTES, 'UTF-8') . '"',
            $body
        );
        $this->assertStringContainsString(self::SCRIPT_TAG, $body);
        $this->assertStringContainsString('href="' . self::CREATE_PATH . '"', $body);
        // Khung không chứa dữ liệu nghiệp vụ, kể cả bản đã escape.
        $this->assertStringNotContainsString($fixture['title'], $body);
        $this->assertStringNotContainsString(htmlspecialchars($fixture['title'], ENT_QUOTES, 'UTF-8'), $body);
        $this->assertStringNotContainsString('<img src=x', $body);
    }

    #[DataProvider('canonicalPageProvider')]
    public function testListShellAcceptsCanonicalPage(string $page): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse($this->pageGet(self::LIST_PATH, ['page' => $page], $auth['secret']));

        $this->assertHtml($response, 200);
        $this->assertStringContainsString('data-page="' . $page . '"', $response->getBody());
    }

    /** @return array<string,array{0:string}> */
    public static function canonicalPageProvider(): array
    {
        return [
            'first' => ['1'],
            'later' => ['3'],
            'max safe JS integer' => ['9007199254740991'],
        ];
    }

    #[DataProvider('invalidPageProvider')]
    public function testListShellRejectsNonCanonicalPage(mixed $page): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse($this->pageGet(self::LIST_PATH, ['page' => $page], $auth['secret']));

        $this->assertHtml($response, 404);
        $this->assertStringNotContainsString(self::SCRIPT_TAG, $response->getBody());
    }

    /** @return array<string,array{0:mixed}> */
    public static function invalidPageProvider(): array
    {
        return [
            'zero' => ['0'],
            'leading zero' => ['01'],
            'negative' => ['-1'],
            'plus sign' => ['+1'],
            'decimal' => ['1.5'],
            'letters' => ['abc'],
            'empty' => [''],
            'trailing space' => ['1 '],
            'leading space' => [' 1'],
            'terminal LF' => ["1\n"],
            'above max safe JS integer' => ['9007199254740992'],
            'array' => [['1']],
        ];
    }

    public function testAdminSeesDetailShellWithShowtimeIdAsAttribute(): void
    {
        $fixture = $this->makeShowtimeFixture();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse($this->pageGet(
            self::DETAIL_PATH,
            ['showtime_id' => (string) $fixture['showtimeId']],
            $auth['secret']
        ));

        $this->assertHtml($response, 200);
        $body = $response->getBody();
        $this->assertStringContainsString('data-view="detail"', $body);
        $this->assertStringContainsString('data-showtime-id="' . $fixture['showtimeId'] . '"', $body);
        $this->assertStringContainsString('data-detail-api="/api/admin/showtimes/detail"', $body);
        $this->assertStringContainsString('data-list-path="/admin/showtimes"', $body);
        $this->assertStringContainsString('data-update-api="/api/admin/showtimes/update"', $body);
        $this->assertStringContainsString('data-publish-api="/api/admin/showtimes/publish"', $body);
        $this->assertStringContainsString('data-cancel-api="/api/admin/showtimes/cancel"', $body);
        $this->assertCsrfAttributes($body, $auth['sessionId']);
        $this->assertStringContainsString(self::SCRIPT_TAG, $body);
        $this->assertStringNotContainsString($fixture['title'], $body);
        $this->assertStringNotContainsString(htmlspecialchars($fixture['title'], ENT_QUOTES, 'UTF-8'), $body);
    }

    /**
     * Bootstrap `d-*` đặt `display` kèm `!important`, đè lên `[hidden]`: phần tử JS ẩn/hiện bằng
     * `hidden` mà mang class này sẽ luôn hiện (lỗi thật: nút Publish/Hủy còn hiện sau khi publish).
     */
    public function testHiddenTogglesDoNotCarryBootstrapDisplayUtilities(): void
    {
        $auth = $this->authenticatedFixture('admin');

        foreach ([
            self::LIST_PATH => [],
            // Form tạo không có phần tử ẩn/hiện nên không nằm trong danh sách.
            self::DETAIL_PATH => ['showtime_id' => '1'],
        ] as $path => $query) {
            $body = $this->dispatchResponse($this->pageGet($path, $query, $auth['secret']))->getBody();
            preg_match_all('/<[a-z][^>]*\shidden(?:\s[^>]*)?>/i', $body, $tags);
            $this->assertNotEmpty($tags[0], "{$path}: phải tìm thấy phần tử `hidden` để kiểm.");
            foreach ($tags[0] as $tag) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\bclass="[^"]*\bd-(?:[a-z]+-)?(?:none|inline|inline-block|block|grid|inline-grid|table|table-cell|table-row|flex|inline-flex)\b/',
                    $tag,
                    "{$path}: phần tử ẩn bằng `hidden` không được mang class display của Bootstrap."
                );
            }
        }
    }

    // ==============================================================
    // Form tạo suất
    // ==============================================================

    public function testAdminSeesCreateFormWithBookableCatalogOnly(): void
    {
        $fixture = $this->makeShowtimeFixture();
        $hidden = $this->makeUnbookableCatalogFixture();
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse($this->pageGet(self::CREATE_PATH, [], $auth['secret']));

        $this->assertHtml($response, 200);
        $body = $response->getBody();
        $this->assertStringContainsString('data-view="create"', $body);
        $this->assertStringContainsString('data-create-api="/api/admin/showtimes"', $body);
        $this->assertStringContainsString('data-detail-path="/admin/showtimes/detail"', $body);
        $this->assertCsrfAttributes($body, $auth['sessionId']);
        $this->assertStringContainsString(self::SCRIPT_TAG, $body);

        // Phim published và phòng active (rạp active) có trong dropdown; tiêu đề chỉ xuất hiện đã escape.
        $this->assertMatchesRegularExpression('/<option value="' . $fixture['movieId'] . '"[ >]/', $body);
        $this->assertMatchesRegularExpression('/<option value="' . $fixture['roomId'] . '"[ >]/', $body);
        $this->assertStringContainsString(htmlspecialchars($fixture['title'], ENT_QUOTES, 'UTF-8'), $body);
        $this->assertStringNotContainsString('<img src=x', $body);

        // Phim draft, phòng tắt, phòng của rạp tắt: Creator sẽ từ chối nên không được liệt kê.
        $this->assertStringNotContainsString($hidden['draftMovieTitle'], $body);
        foreach ($hidden['roomCodes'] as $code) {
            $this->assertStringNotContainsString($code, $body);
        }
    }

    public function testCreateFormCatalogFailureGivesSafeUnavailableHtml(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $fault = new AdminPageProbePdo($this->databaseDsn(), AdminPageProbePdo::FAIL_CATALOG);

        $response = $this->withCoordinatorLock(
            fn (): Response => $this->dispatchResponse(
                $this->pageGet(self::CREATE_PATH, [], $auth['secret']),
                new Database(null, $fault)
            )
        );

        $this->assertHtml($response, 503);
        $this->assertSame(1, $fault->catalogFailures, 'Fault PDO phải ném đúng tại truy vấn danh mục phim.');
        $this->assertStringNotContainsString(AdminPageProbePdo::MESSAGE_MARKER, $response->getBody());
        $this->assertStringNotContainsString(self::SCRIPT_TAG, $response->getBody());
    }

    public function testNonAdminCannotOpenCreateForm(): void
    {
        $auth = $this->authenticatedFixture('customer');

        $response = $this->dispatchResponse($this->pageGet(self::CREATE_PATH, [], $auth['secret']));

        $this->assertHtml($response, 403);
        $this->assertStringNotContainsString('data-csrf-token', $response->getBody());
    }

    public function testDetailShellKeepsLargeCanonicalIdAsText(): void
    {
        $auth = $this->authenticatedFixture('admin');
        $id = (string) PHP_INT_MAX;

        $response = $this->dispatchResponse($this->pageGet(self::DETAIL_PATH, ['showtime_id' => $id], $auth['secret']));

        // Khung không kiểm tồn tại (API detail trả 404); id giữ nguyên dạng chuỗi.
        $this->assertHtml($response, 200);
        $this->assertStringContainsString('data-showtime-id="' . $id . '"', $response->getBody());
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('invalidShowtimeIdProvider')]
    public function testDetailShellRejectsInvalidShowtimeId(array $query): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse($this->pageGet(self::DETAIL_PATH, $query, $auth['secret']));

        $this->assertHtml($response, 404);
        $this->assertStringNotContainsString(self::SCRIPT_TAG, $response->getBody());
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidShowtimeIdProvider(): array
    {
        return [
            'missing' => [[]],
            'zero' => [['showtime_id' => '0']],
            'leading zero' => [['showtime_id' => '01']],
            'negative' => [['showtime_id' => '-1']],
            'letters' => [['showtime_id' => 'abc']],
            'terminal LF' => [['showtime_id' => "1\n"]],
            'leading space' => [['showtime_id' => ' 1']],
            'overflow' => [['showtime_id' => '9223372036854775808']],
            'markup' => [['showtime_id' => '"><script>alert(1)</script>']],
            'array' => [['showtime_id' => ['1']]],
        ];
    }

    // ==============================================================
    // Ranh giới prefix và hồi quy guard JSON
    // ==============================================================

    #[DataProvider('unguardedPathProvider')]
    public function testPathsOutsideAdminPrefixAreNotGuarded(string $path): void
    {
        $sessionsBefore = $this->countSessions();

        $result = $this->dispatchRaw(Request::forTest('GET', $path));

        // Router trả chuỗi từ notFoundHandler: không qua guard, không redirect.
        $this->assertIsString($result);
        $this->assertStringContainsString('404', $result);
        $this->assertSame($sessionsBefore, $this->countSessions());
    }

    /** @return array<string,array{0:string}> */
    public static function unguardedPathProvider(): array
    {
        return [
            'administrator' => ['/administrator'],
            'admin dash' => ['/admin-x'],
        ];
    }

    public function testAdminAtUnknownAdminChildIsForbiddenHtml(): void
    {
        $auth = $this->authenticatedFixture('admin');

        // F1b D6: path chưa map trong vùng admin bị guard chặn 403 trước Router (trước đây là 404).
        $response = $this->dispatchResponse($this->pageGet('/admin/unknown', [], $auth['secret']));

        $this->assertHtml($response, 403);
    }

    public function testJsonGuardResponsesAreUnchanged(): void
    {
        $customer = $this->authenticatedFixture('customer');
        $admin = $this->authenticatedFixture('admin');

        $this->assertJsonGuard(
            $this->dispatchResponse(Request::forTest('GET', '/api/admin/showtimes')),
            401,
            'unauthenticated'
        );
        $this->assertJsonGuard(
            $this->dispatchResponse($this->pageGet('/api/admin/showtimes', [], $customer['secret'])),
            403,
            'forbidden'
        );
        $this->assertJsonGuard(
            $this->dispatchResponse(Request::forTest(
                'POST',
                '/api/admin/showtimes/cancel',
                post: ['showtime_id' => '1'],
                cookies: ['cinema_session' => $admin['secret']]
            )),
            403,
            'invalid_csrf'
        );
    }

    public function testAdminApiListStillReturnsJsonWithoutPageHeaders(): void
    {
        $auth = $this->authenticatedFixture('admin');

        $response = $this->dispatchResponse($this->pageGet('/api/admin/showtimes', [], $auth['secret']));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertArrayNotHasKey('Cache-Control', $response->getHeaders());
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($payload['ok']);
        $this->assertSame(['page' => 1, 'per_page' => 20], array_intersect_key(
            $payload['pagination'],
            ['page' => true, 'per_page' => true]
        ));
    }

    // ==============================================================
    // Helpers
    // ==============================================================

    /**
     * Cinema, room, movie và một suất draft; tiêu đề chứa markup để bắt rò rỉ dữ liệu vào khung.
     *
     * @return array{showtimeId:int,title:string}
     */
    private function makeShowtimeFixture(): array
    {
        $tag = bin2hex(random_bytes(6));
        $pdo = $this->authPdo();

        $pdo->prepare(
            'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute(['admin-page-c-' . $tag, 'Admin Page Test', 'addr', 'Asia/Ho_Chi_Minh']);
        $cinemaId = $this->trackId('cinemas');

        $pdo->prepare(
            'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
             VALUES (?, ?, ?, 1, 1, 1, 1)'
        )->execute([$cinemaId, 'admin-page-r-' . $tag, 'Room ' . $tag]);
        $roomId = $this->trackId('rooms');

        $title = self::XSS_TITLE_PREFIX . ' admin-page ' . $tag;
        $pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 120, "published")'
        )->execute(['admin-page-m-' . $tag, $title]);
        $movieId = $this->trackId('movies');

        $startsAt = $this->dbNow()->modify('+3 days');
        $endsAt = $startsAt->modify('+2 hours');
        $token = $this->dbNow()->format('Y-m-d H:i:s.u');
        $pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, cleanup_minutes, layout_version,
                                    format, language, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 120, 15, 1, "2D", "vi", "draft", ?, ?)'
        )->execute([
            $movieId,
            $roomId,
            $startsAt->format('Y-m-d H:i:s.u'),
            $endsAt->format('Y-m-d H:i:s.u'),
            $endsAt->modify('+15 minutes')->format('Y-m-d H:i:s.u'),
            $startsAt->modify('-2 days')->format('Y-m-d H:i:s.u'),
            $startsAt->modify('-1 hour')->format('Y-m-d H:i:s.u'),
            $title,
            $token,
            $token,
        ]);
        $showtimeId = $this->trackId('showtimes');

        return ['showtimeId' => $showtimeId, 'title' => $title, 'movieId' => $movieId, 'roomId' => $roomId];
    }

    /**
     * Phim draft, phòng tắt trong rạp active, và phòng active trong rạp tắt — đều không tạo suất được.
     *
     * @return array{draftMovieTitle:string,roomCodes:list<string>}
     */
    private function makeUnbookableCatalogFixture(): array
    {
        $tag = bin2hex(random_bytes(6));
        $pdo = $this->authPdo();

        $draftTitle = 'admin-page-draft-movie ' . $tag;
        $pdo->prepare(
            'INSERT INTO movies (slug, title, duration_minutes, status) VALUES (?, ?, 100, "draft")'
        )->execute(['admin-page-dm-' . $tag, $draftTitle]);
        $this->trackId('movies');

        $codes = [];
        foreach ([[1, 0], [0, 1]] as $index => [$cinemaActive, $roomActive]) {
            $pdo->prepare(
                'INSERT INTO cinemas (code, name, address, timezone, is_active) VALUES (?, ?, ?, ?, ?)'
            )->execute(['admin-page-hc' . $index . '-' . $tag, 'Hidden ' . $tag, 'addr', 'Asia/Ho_Chi_Minh', $cinemaActive]);
            $cinemaId = $this->trackId('cinemas');

            $code = 'admin-page-hr' . $index . '-' . $tag;
            $pdo->prepare(
                'INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active)
                 VALUES (?, ?, ?, 1, 1, 1, ?)'
            )->execute([$cinemaId, $code, 'Room ' . $code, $roomActive]);
            $this->trackId('rooms');
            $codes[] = $code;
        }

        return ['draftMovieTitle' => $draftTitle, 'roomCodes' => $codes];
    }

    /** Thu hồi visitor như revokeSession() cũ: true khi đúng một hàng đổi. */
    private function revokeVisitor(int $visitorId): bool
    {
        $statement = $this->authPdo()->prepare(
            'UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND revoked_at IS NULL'
        );
        $statement->execute([$visitorId]);

        return $statement->rowCount() === 1;
    }

    /** Trang ghi phải mang token CSRF của chính session đang xem và tên header API chấp nhận. */
    private function assertCsrfAttributes(string $body, int $sessionId): void
    {
        $context = new AppContext($this->appConfig, $this->database);
        $token = (string) $this->csrfTokenFromCookie($this->sessionCookies[$sessionId]);
        // Token CSRF là session()->token() của Laravel (Q-P4-3).
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{40}\z/', $token);
        $this->assertStringContainsString('data-csrf-token="' . $token . '"', $body);
        $this->assertStringContainsString(
            'data-csrf-header="' . htmlspecialchars($context->csrf->headerName(), ENT_QUOTES, 'UTF-8') . '"',
            $body
        );
    }

    /** @return array{userId:int,sessionId:int,secret:string} */
    private function authenticatedFixture(string $roleCode): array
    {
        // seedUserFixture ghi users rồi user_roles mà không có transaction: nếu ném lỗi giữa chừng,
        // caller không nhận được ID để dọn. Transaction này để tearDown rollback phần đã ghi;
        // track trước commit để vẫn dọn được theo ID nếu commit mất ACK.
        $pdo = $this->authPdo();
        $pdo->beginTransaction();
        $userId = $this->seedUserFixture(
            'admin-page-' . bin2hex(random_bytes(12)) . '@example.com',
            roleCode: $roleCode
        );
        $this->trackUserId($userId);
        if ($pdo->commit() !== true) {
            throw new RuntimeException('commit() trả về false khi seed user fixture.');
        }
        $session = $this->loginCookie($userId, $this->authPdo());
        $this->trackSessionId($session['visitorId']);
        $this->sessionCookies[$session['visitorId']] = $session['cookie'];

        return ['userId' => $userId, 'sessionId' => $session['visitorId'], 'secret' => $session['cookie']];
    }

    /** @param array<string,mixed> $query */
    private function pageGet(string $path, array $query, string $secret): Request
    {
        return Request::forTest('GET', $path, query: $query, cookies: ['cinema_session' => $secret]);
    }

    /** Mỗi request tạo context/router mới, gắn cookie như front controller. */
    private function dispatchRaw(Request $request, ?Database $database = null): mixed
    {
        $result = $this->dispatchLegacy($request, ($database ?? $this->database)->pdo());

        return $this->legacyLastResultWasString ? $result->getBody() : $result;
    }

    private function dispatchResponse(Request $request, ?Database $database = null): Response
    {
        $response = $this->dispatchRaw($request, $database);
        $this->assertInstanceOf(Response::class, $response);
        // Guard và trang không tạo/xoay session nên không phát cookie mới.
        $this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());

        return $response;
    }

    private function assertRedirectToLogin(Response $response): void
    {
        $this->assertSame(302, $response->getStatus());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('', $response->getBody());
    }

    private function assertHtml(Response $response, int $status): void
    {
        $this->assertSame($status, $response->getStatus());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertArrayNotHasKey('Location', $response->getHeaders());
    }

    private function assertJsonGuard(Response $response, int $status, string $error): void
    {
        $this->assertSame($status, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertArrayNotHasKey('Cache-Control', $response->getHeaders());
        $this->assertSame(
            ['ok' => false, 'error' => $error],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function trackId(string $table): int
    {
        $id = (int) $this->authPdo()->lastInsertId();
        $this->ids[$table][] = $id;
        return $id;
    }

    private function dbNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            (string) $this->authPdo()->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),
            new DateTimeZone('UTC')
        );
    }

    private function deleteTracked(string $table): void
    {
        $ids = $this->ids[$table] ?? [];
        if ($ids === []) {
            return;
        }
        $this->assertContains($table, ['showtimes', 'rooms', 'movies', 'cinemas']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->authPdo()->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})");
        $statement->execute($ids);
        $this->assertSame(count($ids), $statement->rowCount(), "Chỉ xóa đúng ID fixture của {$table}.");
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function baselineRows(): array
    {
        $rows = [];
        foreach (self::BUSINESS_TABLES + self::AUTH_TABLES as $table => $orderBy) {
            $rows[$table] = $this->authPdo()
                ->query("SELECT * FROM {$table} ORDER BY {$orderBy}")
                ->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    private function acquireExclusiveLock(): void
    {
        $statement = $this->authPdo()->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute([self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS]);
        $acquired = $statement->fetchColumn();
        // 1 = lấy được; 0 = timeout; NULL = lỗi. Chỉ 1 mới đi tiếp.
        if ($acquired === null || (string) $acquired !== '1') {
            $this->fail('BLOCKED: không lấy được advisory lock ' . self::LOCK_NAME
                . ' (GET_LOCK = ' . var_export($acquired, true) . ').');
        }
        $this->lockHeld = true;
        $this->assertLockHeldByThisConnection();
    }

    private function assertLockHeldByThisConnection(): void
    {
        $statement = $this->authPdo()->prepare('SELECT IS_USED_LOCK(?) AS holder, CONNECTION_ID() AS me');
        $statement->execute([self::LOCK_NAME]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['holder'] === null || (string) $row['holder'] !== (string) $row['me']) {
            throw new RuntimeException('Advisory lock ' . self::LOCK_NAME . ' không do connection DML của test giữ.');
        }
    }

    private function releaseExclusiveLock(): void
    {
        $this->assertLockHeldByThisConnection();
        $statement = $this->authPdo()->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([self::LOCK_NAME]);
        $released = $statement->fetchColumn();
        if ($released === null || (string) $released !== '1') {
            throw new RuntimeException('RELEASE_LOCK = ' . var_export($released, true) . '.');
        }

        // GET_LOCK tái nhập được: sau RELEASE, connection này không được còn giữ lock.
        $check = $this->authPdo()->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        $check->execute([self::LOCK_NAME]);
        $stillMine = $check->fetchColumn();
        if ($stillMine !== null && (string) $stillMine !== '0') {
            throw new RuntimeException('Connection vẫn giữ advisory lock sau RELEASE_LOCK.');
        }

        // Chỉ clear sau khi mọi điều kiện PASS. Lock theo session: nếu connection đã mất, server tự
        // nhả lock và cờ này không còn ý nghĩa bảo vệ.
        $this->lockHeld = false;
    }

    /**
     * Pha DML trên PDO phụ. PDO chính vẫn là coordinator duy nhất giữ advisory lock; PDO phụ
     * không lấy lock. Kiểm lock trên coordinator ngay trước và ngay sau pha: hai lần kiểm
     * KHÔNG nguyên tử, không loại trừ coordinator mất kết nối giữa pha.
     * Không xác minh được ⇒ chặn cleanup, không reconnect.
     *
     * @template T
     * @param callable(): T $phase
     * @return T
     */
    private function withCoordinatorLock(callable $phase): mixed
    {
        try {
            $this->assertLockHeldByThisConnection();
        } catch (Throwable $e) {
            $this->cleanupBlocked = 'coordinator lock không xác minh được trước pha DML phụ: ' . $e->getMessage();
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }

        try {
            $result = $phase();
        } finally {
            try {
                $this->assertLockHeldByThisConnection();
            } catch (Throwable $e) {
                // Không ném trong finally để không che lỗi gốc của pha; tearDown sẽ chặn cleanup.
                $this->cleanupBlocked = 'coordinator lock không xác minh được sau pha DML phụ: ' . $e->getMessage();
            }
        }

        if ($this->cleanupBlocked !== null) {
            $this->fail('BLOCKED: ' . $this->cleanupBlocked);
        }
        return $result;
    }

    /**
     * Không có quyền PROCESS thì chỉ thấy session cùng account; session Sleep có thể là
     * connection còn mở của test trước trong cùng tiến trình PHPUnit nên không tính.
     */
    private function assertNoForeignActiveSessions(): void
    {
        $statement = $this->authPdo()->prepare(
            "SELECT ID, COMMAND, STATE FROM information_schema.PROCESSLIST
             WHERE ID <> CONNECTION_ID() AND DB = ? AND COMMAND NOT IN ('Sleep', 'Daemon')"
        );
        $statement->execute([self::TEST_SCHEMA]);
        $active = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($active !== []) {
            $this->fail('BLOCKED: có session khác đang chạy lệnh trên ' . self::TEST_SCHEMA . ': '
                . json_encode($active, JSON_UNESCAPED_UNICODE));
        }
    }

    private function databaseDsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT')
        );
    }
}

/**
 * PDO seam trên connection riêng: đếm lần tra role và (tùy chọn) ném lỗi đúng tại bước load
 * session, không đổi production code.
 */
final class AdminPageProbePdo extends PDO
{
    public const COUNT_ONLY = 'count_only';
    public const FAIL_LOAD_SESSION = 'fail_load_session';
    public const FAIL_CATALOG = 'fail_catalog';
    public const MESSAGE_MARKER = 'admin-page simulated storage fault';

    public int $roleLookups = 0;
    public int $loadSessionFailures = 0;
    public int $catalogFailures = 0;

    public function __construct(string $dsn, private readonly string $mode)
    {
        parent::__construct(
            $dsn,
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $sql = strtolower(preg_replace('/\s+/', ' ', trim($query)) ?? $query);
        if (str_starts_with($sql, 'select') && str_contains(str_replace('`', '', $sql), 'from roles')) {
            $this->roleLookups++;
        }
        if ($this->mode === self::FAIL_LOAD_SESSION
            && str_starts_with($sql, 'select')
            && str_contains($sql, 'from `user_sessions`')
        ) {
            $this->loadSessionFailures++;
            throw new PDOException(self::MESSAGE_MARKER);
        }
        if ($this->mode === self::FAIL_CATALOG
            && str_starts_with($sql, 'select')
            && str_contains($sql, 'from `movies`')
        ) {
            $this->catalogFailures++;
            throw new PDOException(self::MESSAGE_MARKER);
        }

        return parent::prepare($query, $options);
    }
}
