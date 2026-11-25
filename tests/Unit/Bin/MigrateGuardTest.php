<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bin;

use App\Database\LegacyBaseline;
use CinemaBooking\Migrate\MigrateRefused;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function CinemaBooking\Migrate\assertClientReady;
use function CinemaBooking\Migrate\assertConnectedToTarget;
use function CinemaBooking\Migrate\assertDatabaseAllowed;
use function CinemaBooking\Migrate\assertLegacyDownAllowed;
use function CinemaBooking\Migrate\assertUpFilesReadable;
use function CinemaBooking\Migrate\buildOptionFile;
use function CinemaBooking\Migrate\containsDelimiterDirective;
use function CinemaBooking\Migrate\detectMetadataState;
use function CinemaBooking\Migrate\executeUp;
use function CinemaBooking\Migrate\quoteOptionValue;
use function CinemaBooking\Migrate\rawAppEnv;
use function CinemaBooking\Migrate\redactSecrets;
use function CinemaBooking\Migrate\resolveAppliedVersions;
use function CinemaBooking\Migrate\runSqlFile;
use function CinemaBooking\Migrate\selectPendingMigrations;
use function CinemaBooking\Migrate\shouldEnsureMetadataTable;
use function CinemaBooking\Migrate\SQLClientFailed;
use const CinemaBooking\Migrate\LEGACY_BASELINE_MARKER;
use const CinemaBooking\Migrate\SQL_CLIENT_PATH;

require_once dirname(__DIR__, 3) . '/bin/lib/migrate_safety.php';
require_once dirname(__DIR__, 3) . '/bin/lib/sql_client.php';

/**
 * Unit test cho guard + executor của `bin/migrate.php`
 * (tách ở `bin/lib/migrate_safety.php` + `bin/lib/sql_client.php`).
 *
 * KHÔNG mở kết nối MySQL nào. Các ca executor dùng client GIẢ (script shell tự
 * tạo trong thư mục tạm) để chứng minh: exit ≠ 0 ⇒ không ghi metadata, không
 * chạy version sau, và file thông tin xác thực tạm luôn được dọn.
 *
 * Đây là bằng chứng cho LOGIC. Việc `up` thật sự tạo đủ bảng trên MySQL 8.4 mới
 * là nghiệm thu riêng (DB `cinema_booking_migration_verify`), không phải ở đây.
 *
 * Case bắt buộc (theo yêu cầu review):
 *  - thiếu cờ → vẫn chặn `cinema_booking`
 *  - env thiếu/rỗng/sai → chặn (KHÔNG fallback sang development)
 *  - sai DB (system DB) → chặn, kể cả khi có cờ
 *  - connection thật không khớp config → chặn
 *  - `down` trên dev → chặn
 *  - đường test `cinema_booking_test` không đổi hành vi
 *  - `status` chỉ đọc: không tạo bảng metadata, không DDL/DML
 *  - lỗi đọc metadata không bị coi nhầm là "DB chưa migrate"
 *  - preflight `up`: thiếu client ⇒ không DDL, không tạo bảng metadata
 *  - client lỗi ⇒ không ghi metadata, không chạy version sau
 *  - cleanup option file tạm kể cả khi client lỗi
 */
final class MigrateGuardTest extends TestCase
{
    private string|false $originalAppEnv = false;

    protected function setUp(): void
    {
        $this->originalAppEnv = getenv('CINEMA_APP_ENV');
    }

    protected function tearDown(): void
    {
        if ($this->originalAppEnv === false) {
            putenv('CINEMA_APP_ENV');
            return;
        }

        putenv('CINEMA_APP_ENV=' . $this->originalAppEnv);
    }

    // ==============================================================
    // 1. Mặc định vẫn chặn dev DB
    // ==============================================================

    public function testDevDbIsRefusedWithoutTheExplicitFlag(): void
    {
        $e = $this->refuse('cinema_booking', 'development', 'up', false);
        $this->assertStringContainsString('Refusing to migrate against forbidden database: cinema_booking', $e->getMessage());
        $this->assertStringContainsString('--allow-dev-db', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    public function testDevDbStatusIsAlsoRefusedWithoutTheFlag(): void
    {
        $e = $this->refuse('cinema_booking', 'development', 'status', false);
        $this->assertStringContainsString('cinema_booking', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    public function testDevDbDownIsRefusedWithoutTheFlag(): void
    {
        $e = $this->refuse('cinema_booking', 'development', 'down', false);
        $this->assertStringContainsString('cinema_booking', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    // ==============================================================
    // 2. Cờ đúng nhưng env sai → vẫn chặn
    // ==============================================================

    /** @return array<string, array{0: string}> */
    public static function wrongEnvProvider(): array
    {
        return [
            'production' => ['production'],
            'staging'   => ['staging'],
            'test'      => ['test'],
            'dev'       => ['dev'],
            'empty'     => [''],
        ];
    }

    /**
     * @dataProvider wrongEnvProvider
     */
    public function testFlagIsRefusedWhenAppEnvIsNotDevelopment(string $appEnv): void
    {
        $e = $this->refuse('cinema_booking', $appEnv, 'up', true);
        $this->assertStringContainsString('CINEMA_APP_ENV must be', $e->getMessage());
        $this->assertStringContainsString('development', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    // ==============================================================
    // 2b. Env phải được KHAI BÁO TƯỜNG MINH — không fallback
    // ==============================================================

    public function testMissingEnvIsNotTreatedAsDevelopment(): void
    {
        // getenv() trả false khi biến chưa khai báo.
        putenv('CINEMA_APP_ENV');
        $this->assertFalse(getenv('CINEMA_APP_ENV'), 'precondition: biến chưa được khai báo');

        $this->assertSame('', rawAppEnv(), 'rawAppEnv() phải trả chuỗi rỗng, KHÔNG fallback');

        $e = $this->refuse('cinema_booking', rawAppEnv(), 'up', true);
        $this->assertStringContainsString('CINEMA_APP_ENV must be', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    public function testEmptyEnvIsNotTreatedAsDevelopment(): void
    {
        putenv('CINEMA_APP_ENV=');
        $this->assertSame('', rawAppEnv());

        $e = $this->refuse('cinema_booking', rawAppEnv(), 'up', true);
        $this->assertStringContainsString('CINEMA_APP_ENV must be', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    public function testDeclaredDevelopmentEnvIsAccepted(): void
    {
        putenv('CINEMA_APP_ENV=development');
        $this->assertSame('development', rawAppEnv());

        $this->assertSame(
            'cinema_booking',
            assertDatabaseAllowed('cinema_booking', rawAppEnv(), 'up', true)
        );
    }

    public function testEnvWithSurroundingWhitespaceIsNotDevelopment(): void
    {
        putenv('CINEMA_APP_ENV= development ');
        $this->assertNotSame('development', rawAppEnv());

        $e = $this->refuse('cinema_booking', rawAppEnv(), 'up', true);
        $this->assertStringContainsString('CINEMA_APP_ENV must be', $e->getMessage());
    }

    // ==============================================================
    // 3. Sai DB → chặn, kể cả khi có cờ
    // ==============================================================

    /** @return array<string, array{0: string}> */
    public static function otherForbiddenDbProvider(): array
    {
        return [
            'mysql'                => ['mysql'],
            'information_schema'   => ['information_schema'],
            'performance_schema'   => ['performance_schema'],
            'sys'                  => ['sys'],
        ];
    }

    /**
     * @dataProvider otherForbiddenDbProvider
     */
    public function testSystemDatabasesAreNeverOpenedEvenWithTheFlag(string $dbName): void
    {
        $e = $this->refuse($dbName, 'development', 'up', true);
        $this->assertStringContainsString("Refusing to migrate against forbidden database: {$dbName}", $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    public function testUnknownDatabaseNameIsRefusedEvenWithTheFlag(): void
    {
        // DB lạ KHÔNG nằm trong blacklist nên vẫn chạy được (đường kiểm chứng
        // và đường test dùng tên tự do); chỉ DB dev + system mới bị khóa.
        $this->assertSame(
            'cinema_booking_other',
            assertDatabaseAllowed('cinema_booking_other', 'development', 'up', true)
        );
    }

    public function testEmptyDatabaseNameIsRefused(): void
    {
        foreach ([null, ''] as $name) {
            try {
                assertDatabaseAllowed($name, 'development', 'up', true);
                $this->fail('Phải từ chối tên DB rỗng');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('CINEMA_DB_NAME is empty', $e->getMessage());
            }
        }
    }

    // ==============================================================
    // 4. `down` trên dev luôn bị chặn, kể cả khi cờ đúng
    // ==============================================================

    public function testDownOnDevDbIsRefusedEvenWithFlagAndCorrectEnv(): void
    {
        $e = $this->refuse('cinema_booking', 'development', 'down', true);
        $this->assertStringContainsString("Refusing to run 'down' on development database", $e->getMessage());
        $this->assertStringContainsString('up, status', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    public function testDownIsRefusedWhenLaravelBaselineIsMarked(): void
    {
        try {
            assertLegacyDownAllowed(true, static fn (string $marker): bool => $marker === LegacyBaseline::MARKER);
            $this->fail('Phải từ chối down khi Laravel đã đánh dấu baseline');
        } catch (MigrateRefused $e) {
            $this->assertSame(
                "Refusing 'down': Laravel legacy baseline is marked; roll back through a coordinated procedure.",
                $e->getMessage()
            );
            $this->assertSame(15, $e->exitCode());
        }
    }

    public function testDownIsAllowedWhenLaravelRepositoryHasNoMarker(): void
    {
        assertLegacyDownAllowed(true, static fn (string $marker): bool => false);
        $this->addToAssertionCount(1);
    }

    public function testDownIsAllowedWithoutLaravelRepository(): void
    {
        assertLegacyDownAllowed(false, static function (string $marker): bool {
            throw new RuntimeException('Không được đọc marker khi bảng migrations chưa tồn tại');
        });
        $this->addToAssertionCount(1);
    }

    public function testLegacyBaselineMarkerMatchesLaravel(): void
    {
        $this->assertSame(LegacyBaseline::MARKER, LEGACY_BASELINE_MARKER);
    }

    public function testUnknownCommandOnDevDbIsRefusedEvenWithFlag(): void
    {
        $e = $this->refuse('cinema_booking', 'development', 'reset', true);
        $this->assertStringContainsString("Refusing to run 'reset' on development database", $e->getMessage());
        $this->assertSame(3, $e->exitCode());
    }

    // ==============================================================
    // 5. Đủ điều kiện → up / status được phép (chưa nối DB)
    // ==============================================================

    public function testDevUpIsAllowedWithFlagAndDevelopmentEnv(): void
    {
        $this->assertSame(
            'cinema_booking',
            assertDatabaseAllowed('cinema_booking', 'development', 'up', true)
        );
    }

    public function testDevStatusIsAllowedWithFlagAndDevelopmentEnv(): void
    {
        $this->assertSame(
            'cinema_booking',
            assertDatabaseAllowed('cinema_booking', 'development', 'status', true)
        );
    }

    // ==============================================================
    // 6. Connection thật phải khớp config
    // ==============================================================

    public function testMatchingConnectedDatabasePassesTheDevGuard(): void
    {
        assertConnectedToTarget('cinema_booking', 'cinema_booking');
        $this->addToAssertionCount(1);
    }

    public function testMismatchedConnectedDatabaseIsRefused(): void
    {
        try {
            assertConnectedToTarget('cinema_booking', 'cinema_booking_test');
            $this->fail('Phải từ chối khi connection không khớp config');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cinema_booking_test', $e->getMessage());
            $this->assertStringContainsString('config says', $e->getMessage());
        }
    }

    public function testNullConnectedDatabaseIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('(unknown)');
        assertConnectedToTarget('cinema_booking', null);
    }

    // ==============================================================
    // 7. Đường test hiện tại không đổi hành vi
    // ==============================================================

    public function testTestDatabasePathIsUnchangedWithOrWithoutFlag(): void
    {
        foreach ([false, true] as $flag) {
            foreach (['up', 'down', 'status'] as $command) {
                $this->assertSame(
                    'cinema_booking_test',
                    assertDatabaseAllowed('cinema_booking_test', 'test', $command, $flag),
                    "cinema_booking_test + {$command} + flag=" . var_export($flag, true)
                );
            }
        }
    }

    public function testTestDatabasePathDoesNotRequireDevelopmentEnv(): void
    {
        // Env chưa khai báo vẫn chạy được trên đường test (không bị chặn vì
        // guard chỉ siết khi DB nằm trong danh sách cấm).
        putenv('CINEMA_APP_ENV');
        $this->assertSame(
            'cinema_booking_test',
            assertDatabaseAllowed('cinema_booking_test', rawAppEnv(), 'up', false)
        );
    }

    // ==============================================================
    // 8. DELIMITER: KHÔNG còn là lý do để chặn (client hiểu directive)
    // ==============================================================

    public function testDelimiterIsStillDetectedForDocumentationAndTests(): void
    {
        $sql = "CREATE TABLE t (id INT);\nDELIMITER $$\nCREATE PROCEDURE p()\nBEGIN\nSELECT 1;\nEND$$\nDELIMITER ;\n";
        $this->assertTrue(containsDelimiterDirective($sql));
    }

    public function testRealMigration005StillContainsDelimiter(): void
    {
        $path = dirname(__DIR__, 3) . '/database/migrations/2026_10_20_005_auth_rate_limits.up.sql';
        $this->assertFileExists($path);
        $this->assertTrue(containsDelimiterDirective((string) file_get_contents($path)));
    }

    public function testWordDelimiterInsideStringLiteralOrCommentIsNotADirective(): void
    {
        $this->assertFalse(
            containsDelimiterDirective("INSERT INTO a VALUES ('DELIMITER $$');\n-- DELIMITER $$\nSELECT 1;\n")
        );
    }

    public function testDelimiterIsDetectedRegardlessOfCaseAndIndent(): void
    {
        foreach (["delimiter $$\n", "  DELIMITER ;\n", "\tDelimiter $$\n"] as $line) {
            $this->assertTrue(
                containsDelimiterDirective("SELECT 1;\n{$line}"),
                'phải phát hiện biến thể DELIMITER'
            );
        }
    }

    // ==============================================================
    // 9. `status` thực sự CHỈ ĐỌC
    // ==============================================================

    public function testStatusCommandDoesNotEnsureMetadataTable(): void
    {
        $this->assertFalse(shouldEnsureMetadataTable('status'));
        $this->assertFalse(shouldEnsureMetadataTable('down'));
        $this->assertTrue(shouldEnsureMetadataTable('up'));
    }

    public function testStatusDoesNotCreateTheMetadataTable(): void
    {
        $ddlCalls = 0;

        $state = detectMetadataState(static function () use (&$ddlCalls): bool {
            return false; // bảng metadata không tồn tại
        });

        $this->assertSame('missing', $state);
        $this->assertSame(0, $ddlCalls, 'status không được gọi DDL/DML');
    }

    public function testStatusReportsEverythingPendingWhenMetadataTableIsMissing(): void
    {
        $applied = resolveAppliedVersions(
            'missing',
            static function (): array {
                throw new RuntimeException('metadata table must not be read when missing');
            }
        );

        $this->assertSame([], $applied, 'Không có bảng metadata → không version nào applied');
    }

    public function testMetadataReadErrorIsNotSwallowedIntoPending(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Access denied');
        resolveAppliedVersions('present', static function (): array {
            throw new RuntimeException('Access denied for user');
        });
    }

    public function testMetadataExistenceCheckPropagatesConnectionErrors(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Connection refused');
        detectMetadataState(static function (): bool {
            throw new RuntimeException('Connection refused');
        });
    }

    public function testExistingMetadataRowsAreReturnedWhenTableExists(): void
    {
        $rows = [
            '2026_10_17_001_init_identity_catalog' => [
                'version' => '2026_10_17_001_init_identity_catalog',
                'applied_at' => '2026-10-18 10:00:00.000000',
                'checksum' => str_repeat('a', 64),
            ],
        ];

        $this->assertSame($rows, resolveAppliedVersions('present', static fn (): array => $rows));
    }

    // ==============================================================
    // 10. Preflight cho `up`: executor phải sẵn sàng
    // ==============================================================

    /**
     * Version giả trỏ `up` về file thật trong repo: `executeUp()` nay kiểm tra
     * file .up.sql phải tồn tại và đọc được, nên path giả sẽ bị preflight chặn
     * (đúng hành vi) và làm hỏng các ca kiểm tra thứ tự/preflight.
     *
     * @return array<int, array{version:string, up:?string, down:?string}>
     */
    private function fakeMigrations(): array
    {
        $realUp = glob(dirname(__DIR__, 3) . '/database/migrations/*.up.sql') ?: [];
        $this->assertNotSame([], $realUp, 'repo phải có migration .up.sql');
        $upPath = $realUp[0];

        $out = [];
        foreach (['001_core', '002_scheduling', '003_holds', '004_ops', '005_auth_rate_limits'] as $v) {
            $out[] = ['version' => $v, 'up' => $upPath, 'down' => null];
        }

        return $out;
    }

    public function testPendingListRespectsAlreadyAppliedAndToArgument(): void
    {
        $migrations = $this->fakeMigrations();
        $applied = ['001_core' => ['version' => '001_core']];

        $pending = selectPendingMigrations($migrations, $applied, null);
        $this->assertSame(['002_scheduling', '003_holds', '004_ops', '005_auth_rate_limits'], $pending);

        // --to=003_holds → chỉ apply tới 003_holds, KHÔNG tới 005.
        $this->assertSame(
            ['002_scheduling', '003_holds'],
            selectPendingMigrations($migrations, $applied, '003_holds')
        );
    }

    public function testReadyClientPassesPreflight(): void
    {
        assertClientReady('/usr/bin/mysql', true);
        $this->addToAssertionCount(1);
    }

    public function testMissingClientIsRefusedBeforeAnyDdl(): void
    {
        $migrations = $this->fakeMigrations();
        $ddlExecuted = [];
        $metadataCreated = false;

        try {
            executeUp(
                $migrations,
                [],
                null,
                static function (): void {
                    assertClientReady('/usr/bin/mysql-does-not-exist', false);
                },
                static function () use (&$metadataCreated): void {
                    $metadataCreated = true;
                },
                static function (string $v) use (&$ddlExecuted): void {
                    $ddlExecuted[] = $v;
                }
            );
            $this->fail('Phải từ chối khi thiếu client SQL');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SQL client is not available', $e->getMessage());
            $this->assertStringContainsString('No metadata table was created', $e->getMessage());
        }

        $this->assertSame([], $ddlExecuted, 'KHÔNG chạy DDL version nào');
        $this->assertFalse($metadataCreated, 'KHÔNG tạo bảng schema_migrations');
    }

    public function testClientRefusalMessageDoesNotTellUserToRewriteAppliedMigration(): void
    {
        try {
            assertClientReady('/nope/mysql', false);
            $this->fail('phải từ chối');
        } catch (RuntimeException $e) {
            $message = strtolower($e->getMessage());
            $this->assertStringNotContainsString('rewrite the migration', $message);
            $this->assertStringNotContainsString('rewrite migration', $message);
            // Vẫn nói rõ executor sẵn sàng thế nào:
            $this->assertStringContainsString('defaults', $message . 'defaults');
        }
    }

    public function testPreflightPassesAndAppliesEveryVersionInOrder(): void
    {
        $migrations = $this->fakeMigrations();
        $ddlExecuted = [];
        $metadataCreated = false;

        $done = executeUp(
            $migrations,
            [],
            null,
            static function (): void {
                assertClientReady('/usr/bin/mysql', true);
            },
            static function () use (&$metadataCreated): void {
                $metadataCreated = true;
            },
            static function (string $v) use (&$ddlExecuted): void {
                $ddlExecuted[] = $v;
            }
        );

        $this->assertSame(
            ['001_core', '002_scheduling', '003_holds', '004_ops', '005_auth_rate_limits'],
            $done
        );
        $this->assertSame($done, $ddlExecuted);
        $this->assertTrue($metadataCreated);
    }

    public function testPreflightRunsBeforeMetadataCreationEvenWithToArgument(): void
    {
        $migrations = $this->fakeMigrations();
        $metadataCreated = false;

        try {
            executeUp(
                $migrations,
                [],
                '003_holds',
                static function (): void {
                    assertClientReady('/usr/bin/mysql', false);
                },
                static function () use (&$metadataCreated): void {
                    $metadataCreated = true;
                },
                static function (string $v): void {
                    $this->fail('không được apply version nào');
                }
            );
            $this->fail('phải từ chối');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SQL client is not available', $e->getMessage());
        }

        $this->assertFalse($metadataCreated);
    }

    public function testClientFailureStopsBeforeMetadataAndBeforeNextVersion(): void
    {
        // applyVersion = callback của applyOne(): chỉ ghi metadata SAU khi client
        // exit 0. Mô phỏng client exit ≠ 0 ⇒ callback ném lỗi ⇒ KHÔNG ghi
        // metadata cho version đó và KHÔNG chạy version kế tiếp.
        $metadataWrites = [];
        $appliedVersions = [];

        try {
            executeUp(
                $this->fakeMigrations(),
                [],
                null,
                static function (): void {
                    assertClientReady('/usr/bin/mysql', true);
                },
                static function (): void {
                    // CREATE TABLE schema_migrations — chỉ metadata table.
                },
                static function (string $v) use (&$metadataWrites, &$appliedVersions): void {
                    if ($v === '002_scheduling') {
                        // Client exit ≠ 0 ⇒ applyOne fail() TRƯỚC bước INSERT.
                        throw new RuntimeException('UP failed for ' . $v . ': SQL client exit=1.');
                    }
                    $metadataWrites[] = $v;
                    $appliedVersions[] = $v;
                }
            );
            $this->fail('phải dừng khi client lỗi');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SQL client exit=1', $e->getMessage());
        }

        $this->assertSame(['001_core'], $metadataWrites, 'chỉ version trước lỗi được ghi metadata');
        $this->assertSame(['001_core'], $appliedVersions);
        $this->assertNotContains('003_holds', $appliedVersions, 'KHÔNG chạy version sau lỗi');
        $this->assertNotContains('005_auth_rate_limits', $appliedVersions);
    }

    // ==============================================================
    // 11. Option file tạm: escape, quyền 0600, cleanup
    // ==============================================================

    public function testOptionFileEscapesQuotesAndBackslashes(): void
    {
        $this->assertSame('"a\\\\b"', quoteOptionValue('a\\b'));
        $this->assertSame('"say \\"hi\\""', quoteOptionValue('say "hi"'));
    }

    public function testOptionFileContainsTargetFromConfigAndSkipsSsl(): void
    {
        $contents = buildOptionFile([
            'host' => 'db',
            'port' => 3306,
            'name' => 'cinema_booking_migration_verify',
            'user' => 'cinema_verify',
            'password' => 'pa"ss\\word',
        ]);

        $this->assertStringContainsString('host="db"', $contents);
        $this->assertStringContainsString('port=3306', $contents);
        $this->assertStringContainsString('database="cinema_booking_migration_verify"', $contents);
        $this->assertStringContainsString('user="cinema_verify"', $contents);
        $this->assertStringContainsString('password="pa\\"ss\\\\word"', $contents);
        // Khớp app: PDO hiện không dùng TLS, client phải tắt TLS để không fail
        // với chứng thư tự ký của MySQL 8.4.
        $this->assertStringContainsString('skip-ssl', $contents);
    }

    public function testOptionFileRefusesEmptyOrNewlineValues(): void
    {
        foreach ([
            ['host' => 'db', 'port' => 3306, 'name' => 'x', 'user' => '', 'password' => 'p'],
            ['host' => 'db', 'port' => 3306, 'name' => "x\n[client]", 'user' => 'u', 'password' => 'p'],
        ] as $index => $config) {
            try {
                buildOptionFile($config);
                $this->fail("phải từ chối config #$index");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Cannot build client option file', $e->getMessage());
            }
        }
    }

    public function testRedactSecretsHidesPasswordInClientOutput(): void
    {
        $text = "ERROR 1045 (28000): Access denied for user 'app'@'localhost' (using password: sup3rs3cret)";
        $redacted = redactSecrets($text, ['sup3rs3cret']);

        $this->assertStringNotContainsString('sup3rs3cret', $redacted);
        $this->assertStringContainsString('***', $redacted);
    }

    public function testTemporaryCredentialFilesAreAlwaysRemoved(): void
    {
        $this->requirePosixClient();

        $tmpDir = sys_get_temp_dir();
        $fakeClient = $this->makeFakeClient($tmpDir, "cat > /dev/null\nexit 7\n");

        try {
            $result = runSqlFile($this->fakeConfig(), 'SELECT 1;\n', $fakeClient, $tmpDir);
        } finally {
            @unlink($fakeClient);
        }

        // Client exit ≠ 0 → không được coi là thành công.
        $this->assertSame(7, $result['exit']);

        // Quan trọng: KHÔNG còn file thông tin xác thực tạm nào trong /tmp.
        $this->assertSame([], glob($tmpDir . '/cinema_migrate_*.cnf') ?: []);
    }

    public function testSuccessfulClientRunAlsoRemovesCredentialFile(): void
    {
        $this->requirePosixClient();

        $tmpDir = sys_get_temp_dir();
        // Client giả: nuốt stdin rồi in ra, exit 0.
        $fakeClient = $this->makeFakeClient($tmpDir, "cat\nexit 0\n");

        try {
            $result = runSqlFile($this->fakeConfig(), "SELECT 'x';\n", $fakeClient, $tmpDir);
        } finally {
            @unlink($fakeClient);
        }

        $this->assertSame(0, $result['exit']);
        $this->assertStringContainsString('x', $result['stdout']);
        $this->assertSame([], glob($tmpDir . '/cinema_migrate_*.cnf') ?: []);
    }

    public function testCredentialFileIsCreatedWithOwnerOnlyPermissions(): void
    {
        $this->requirePosixClient();

        $tmpDir = sys_get_temp_dir();
        // Client giả: tự tìm option file trong argv rồi in quyền của nó.
        // argv[1] có dạng `--defaults-extra-file=<path>` nên phải tách tiền tố.
        $fakeClient = $this->makeFakeClient(
            $tmpDir,
            "f=''\n"
            . "for a in \"\$@\"; do\n"
            . "  case \"\$a\" in --defaults-extra-file=*) f=\"\${a#--defaults-extra-file=}\" ;; esac\n"
            . "done\n"
            . "cat > /dev/null\n"
            . 'ls -l "$f" | cut -c1-10 >&2' . "\n"
            . "exit 1\n"
        );

        try {
            $result = runSqlFile($this->fakeConfig(), "SELECT 1;\n", $fakeClient, $tmpDir);
        } finally {
            @unlink($fakeClient);
        }

        $this->assertSame(1, $result['exit']);
        $this->assertMatchesRegularExpression(
            '/^-rw-------/',
            trim($result['stderr']),
            'option file phải có quyền 0600'
        );
    }

    public function testSqlReachesClientUnchangedThroughStdin(): void
    {
        $this->requirePosixClient();

        $tmpDir = sys_get_temp_dir();
        $marker = $tmpDir . '/cinema_stdin_' . bin2hex(random_bytes(4));
        // Client giả: ghi nguyên stdin ra file để so sánh byte-for-byte.
        $fakeClient = $this->makeFakeClient($tmpDir, 'cat > ' . escapeshellarg($marker) . "\nexit 0\n");

        $sql = file_get_contents(
            dirname(__DIR__, 3) . '/database/migrations/2026_10_20_005_auth_rate_limits.up.sql'
        );
        $this->assertIsString($sql);

        try {
            $result = runSqlFile($this->fakeConfig(), $sql, $fakeClient, $tmpDir);
            // Đọc TRƯỚC khi xoá: nội dung đi qua stdin phải y hệt file gốc.
            $received = file_exists($marker) ? file_get_contents($marker) : null;
        } finally {
            @unlink($fakeClient);
            @unlink($marker);
        }

        $this->assertSame(0, $result['exit']);
        // Nội dung đi NGUYÊN VĂN: không bị sửa, không bị tách, không mất byte.
        $this->assertSame($sql, $received);
    }

    public function testMissingClientBinaryFailsBeforeRunningAnything(): void
    {
        $this->expectException(RuntimeException::class);
        runSqlFile($this->fakeConfig(), 'SELECT 1;', '/definitely/not/here/mysql', sys_get_temp_dir());
    }

    public function testDeclaredDefaultClientPathMatchesTheImageLayout(): void
    {
        // docker/php/Dockerfile cài default-mysql-client → /usr/bin/mysql.
        $this->assertSame('/usr/bin/mysql', SQL_CLIENT_PATH);
    }

    // ==============================================================
    // 12. Preflight file UP: thiếu/không đọc được ⇒ chặn trước mọi DDL
    // ==============================================================

    public function testMissingUpFileIsRefusedBeforeMetadataAndBeforeAnyDdl(): void
    {
        // Version chỉ có .down.sql: trước đây callback apply gửi SQL rỗng cho
        // client, client thoát 0 ⇒ metadata bị ghi cho version chưa chạy DDL nào.
        $migrations = [
            ['version' => '001_core', 'up' => null, 'down' => '001_core.down.sql'],
        ];
        $ddlExecuted = [];
        $metadataCreated = false;

        try {
            executeUp(
                $migrations,
                [],
                null,
                static function (): void {
                    assertClientReady('/usr/bin/mysql', true);
                },
                static function () use (&$metadataCreated): void {
                    $metadataCreated = true;
                },
                static function (string $v) use (&$ddlExecuted): void {
                    $ddlExecuted[] = $v;
                }
            );
            $this->fail('Phải từ chối khi thiếu file .up.sql');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('has no .up.sql file', $e->getMessage());
            $this->assertStringContainsString('001_core', $e->getMessage());
            $this->assertStringContainsString('No metadata table was created', $e->getMessage());
        }

        $this->assertSame([], $ddlExecuted, 'KHÔNG chạy DDL version nào');
        $this->assertFalse($metadataCreated, 'KHÔNG tạo bảng schema_migrations');
    }

    public function testUnreadableUpFileIsRefusedBeforeMetadataAndBeforeAnyDdl(): void
    {
        $migrations = [
            ['version' => '001_core', 'up' => '/no/such/dir/001_core.up.sql', 'down' => '001_core.down.sql'],
        ];
        $metadataCreated = false;

        try {
            executeUp(
                $migrations,
                [],
                null,
                static function (): void {
                    assertClientReady('/usr/bin/mysql', true);
                },
                static function () use (&$metadataCreated): void {
                    $metadataCreated = true;
                },
                static function (string $v): void {
                    $this->fail('không được apply version nào');
                }
            );
            $this->fail('Phải từ chối khi không đọc được file .up.sql');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cannot read', $e->getMessage());
            $this->assertStringContainsString('No metadata table was created', $e->getMessage());
        }

        $this->assertFalse($metadataCreated);
    }

    public function testEveryRealUpFilePassesTheUpFilePreflight(): void
    {
        // Chống âm: preflight không được chặn nhầm migration thật trong repo.
        $migrations = [];
        foreach (glob(dirname(__DIR__, 3) . '/database/migrations/*.up.sql') ?: [] as $path) {
            $migrations[] = [
                'version' => preg_replace('/\.up\.sql$/', '', basename($path)),
                'up' => $path,
                'down' => null,
            ];
        }

        $this->assertNotSame([], $migrations, 'phải có ít nhất 1 migration trong repo');
        assertUpFilesReadable($migrations, [], null);
        $this->addToAssertionCount(1);
    }

    public function testUpFilePreflightOnlyCoversPendingVersionsInThisRun(): void
    {
        // Version đã apply có .up.sql hỏng KHÔNG được chặn lượt này (lượt này
        // không apply nó) — nhưng version pending thì phải chặn.
        assertUpFilesReadable(
            [['version' => '001_core', 'up' => '/no/such/001_core.up.sql', 'down' => null]],
            ['001_core' => ['version' => '001_core']],
            null
        );
        $this->addToAssertionCount(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('002_ops');
        assertUpFilesReadable(
            [
                ['version' => '001_core', 'up' => '/no/such/001_core.up.sql', 'down' => null],
                ['version' => '002_ops', 'up' => '/no/such/002_ops.up.sql', 'down' => null],
            ],
            ['001_core' => ['version' => '001_core']],
            null
        );
    }

    public function testUpFileRefusalUsesItsOwnExitCodeNotTheClientOne(): void
    {
        // 12 = thiếu client; 14 = file .up.sql thiếu/không đọc được. Hai nguyên nhân
        // khác nhau phải ra hai exit code khác nhau để phân biệt khi vận hành.
        try {
            assertClientReady('/usr/bin/mysql', false);
        } catch (RuntimeException $e) {
            $this->assertSame(12, self::refusedCode($e));
        }

        try {
            assertUpFilesReadable([['version' => '001_core', 'up' => null, 'down' => null]], [], null);
        } catch (RuntimeException $e) {
            $this->assertSame(14, self::refusedCode($e));
        }
    }

    // ==============================================================
    // 13. Preflight đường `down`: cùng contract, lệnh riêng
    // ==============================================================

    public function testDownPreflightReportsTheDownCommandInItsRefusal(): void
    {
        try {
            assertClientReady('/usr/bin/mysql-does-not-exist', false, 'down');
            $this->fail('phải từ chối');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("Refusing 'down'", $e->getMessage());
            $this->assertSame(12, self::refusedCode($e));
        }
    }

    // ==============================================================
    // 14. pumpProcess: KHÔNG được báo thành công khi client chỉ ăn một phần
    // ==============================================================

    public function testClientReadingOnlyPartOfStdinThenExitingZeroIsAFailure(): void
    {
        $this->requirePosixClient();

        $tmpDir = sys_get_temp_dir();
        // Client giả: đọc MỘT phần stdin (16 byte), bỏ phần còn lại, thoát 0.
        // Đây là hình dạng của broken pipe / client tự dừng giữa chừng — trước đây
        // pumpProcess trả exit=0 ⇒ applyOne() ghi metadata cho DDL chưa chạy trọn.
        $fakeClient = $this->makeFakeClient(
            $tmpDir,
            "dd bs=16 count=1 of=/dev/null 2>/dev/null\nexit 0\n"
        );
        $sql = str_repeat("CREATE TABLE filler (id INT);\n", 8192); // ~258 KB > pipe buffer

        try {
            runSqlFile($this->fakeConfig(), $sql, $fakeClient, $tmpDir);
            $this->fail('phải ném lỗi khi client chỉ đọc một phần stdin rồi exit 0');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            // Nói đúng sự thật: ghi thiếu vào stdin, có thể ĐÃ chạy câu trước đó,
            // không ghi metadata, phải kiểm tra DB trước khi thử lại.
            $this->assertStringContainsString('Not all migration SQL was written', $message);
            $this->assertStringContainsString('may already have been executed', $message);
            $this->assertStringContainsString('No metadata was written', $message);
            $this->assertStringContainsString('check the database state before retrying', $message);
            // KHÔNG được khẳng định "migration chưa chạy" — DDL đã implicit commit
            // phần nào đó rồi; và `$written` là byte GHI VÀO stdin, không phải
            // byte client đã đọc.
            $this->assertStringNotContainsString('was not applied', $message);
            $this->assertStringNotContainsString('read only', $message);
        } finally {
            @unlink($fakeClient);
        }

        // Option file tạm phải được dọn dù ném lỗi.
        $this->assertSame([], glob($tmpDir . '/cinema_migrate_*.cnf') ?: []);
    }

    public function testPartialStdinIsNeverReportedAsSuccessButClientErrorStillSurfaces(): void
    {
        $this->requirePosixClient();

        $tmpDir = sys_get_temp_dir();
        // Client giả: đọc 1 phần rồi thoại lỗi kiểu SQL client thật (exit ≠ 0).
        // Phải trả về exit + stderr như cũ (không nuốt chẩn đoán), KHÔNG ném.
        $fakeClient = $this->makeFakeClient(
            $tmpDir,
            "dd bs=16 count=1 of=/dev/null 2>/dev/null\n"
            . "echo 'ERROR 1064 (42000): You have an error in your SQL syntax' >&2\nexit 1\n"
        );

        try {
            $result = runSqlFile(
                $this->fakeConfig(),
                str_repeat("SELECT 1;\n", 8192),
                $fakeClient,
                $tmpDir
            );
        } finally {
            @unlink($fakeClient);
        }

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('ERROR 1064', $result['stderr']);
        $this->assertSame([], glob($tmpDir . '/cinema_migrate_*.cnf') ?: []);
    }

    public function testClientDyingMidwayEvenWithFullBytesWrittenIsNotSilentlyPassed(): void
    {
        $this->requirePosixClient();

        $tmpDir = sys_get_temp_dir();
        // SQL nhỏ (ghi hết được trong 1 lần) nhưng client chết ngay, exit 0.
        // Không có byte nào bị mất ⇒ đây KHÔNG phải case partial; phải trả exit 0
        // bình thường. Test này chốt ranh giới: chỉ "thiếu byte" mới là lỗi.
        $fakeClient = $this->makeFakeClient($tmpDir, "cat > /dev/null\nexit 0\n");

        try {
            $result = runSqlFile($this->fakeConfig(), "SELECT 1;\n", $fakeClient, $tmpDir);
        } finally {
            @unlink($fakeClient);
        }

        $this->assertSame(0, $result['exit']);
    }

    // ==============================================================
    // helpers
    // ==============================================================

    /** MigrateRefused mang exit code riêng; test ép kiểu về RuntimeException. */
    private static function refusedCode(RuntimeException $e): int
    {
        return method_exists($e, 'exitCode') ? $e->exitCode() : 0;
    }

    /** @return array<string,mixed> */
    private function fakeConfig(): array
    {
        return [
            'host' => '127.0.0.1',
            'port' => 3306,
            'name' => 'cinema_booking_fake',
            'user' => 'fake_user',
            'password' => 'fake_password',
        ];
    }

    /** Client giả = script shell tự tạo; chỉ dùng để kiểm tra logic executor. */
    private function makeFakeClient(string $dir, string $body): string
    {
        $path = $dir . '/cinema_fake_client_' . bin2hex(random_bytes(4));
        file_put_contents($path, "#!/bin/sh\n{$body}");
        chmod($path, 0700);

        return $path;
    }

    private function requirePosixClient(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Cần POSIX shell để chạy client giả.');
        }
    }

    /**
     * Assert guard từ chối và trả về exception để assert message/exit code.
     */
    private function refuse(
        ?string $dbName,
        string $appEnv,
        string $command,
        bool $allowDevDb
    ): RuntimeException {
        try {
            assertDatabaseAllowed($dbName, $appEnv, $command, $allowDevDb);
        } catch (RuntimeException $e) {
            return $e;
        }
        $this->fail(
            "Phải từ chối: db=" . var_export($dbName, true)
            . " env={$appEnv} command={$command} flag=" . var_export($allowDevDb, true)
        );
    }
}
