<?php

declare(strict_types=1);

namespace App\Tests\Feature\Console;

use App\Contracts\Payment\QueryResult;
use App\Contracts\PaymentGateway;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\HoldException;
use App\Services\HoldService;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\ArtisanProcessTrait;
use App\Tests\Support\BookingMailJobs;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\ForeignCandidateGuard;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;

/** Lỗi của ba lệnh định kỳ: suất kế vẫn chạy, tham số bị chặn trước DB, stderr không lộ thông điệp lỗi. */
final class ExpiryCommandRecoveryTest extends TestCase
{
    use BookingFixtureTrait;
    use ArtisanProcessTrait;
    use ForeignCandidateGuard;

    /** @var list<PDO> PDO app đã nối lại sau lỗi, theo thứ tự */
    private array $reconnected = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        try {
            $this->tearDownHoldFixture('ExpiryCommandRecoveryTest');
        } finally {
            parent::tearDown();
        }
    }

    public function test_failed_showtime_does_not_stop_next_showtime(): void
    {
        $service = new HoldService(LaravelConnection::on($this->pdo));
        $first = $this->makeFixture();
        $second = $this->makeFixture();
        $dueFirst = $service->create($this->makeSession(), $first['showtimeId'], [$first['seats'][0]]);
        $dueSecond = $service->create($this->makeSession(), $second['showtimeId'], [$second['seats'][0]]);
        $this->forceExpired($dueFirst['publicCode']);
        $this->forceExpired($dueSecond['publicCode']);

        $fault = $this->failNextCommitOnAppConnection();

        $exit = Artisan::call('cinema:expire-holds');
        $output = Artisan::output();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString("[expire-holds] Suất {$first['showtimeId']} lỗi: " . HoldException::class, $output);
        $this->assertStringContainsString('expired_holds=1 showtimes=2 failed=1', $output);
        $this->assertStringNotContainsString('injected commit failure', $output);
        $this->assertReconnectedToVerify($fault);
        $this->assertSame('active', $this->holdByCode($dueFirst['publicCode'])['status']);
        $this->assertSame('expired', $this->holdByCode($dueSecond['publicCode'])['status']);
        $this->assertSame('available', $this->seat($second['showtimeId'], $second['seats'][0])['status']);
    }

    public function test_failed_showtime_does_not_stop_next_booking_showtime(): void
    {
        $service = new BookingService(LaravelConnection::on($this->pdo));
        $due = [];
        foreach ([$this->makeFixture(), $this->makeFixture()] as $fixture) {
            $customer = $this->makeCustomer();
            $holdCode = $this->holdFor($customer['sessionId'], $fixture['showtimeId'], [$fixture['seats'][0]]);
            $code = $service->createFromHold($customer['sessionId'], $customer['userId'], $holdCode)['code'];
            $this->forceBookingExpired($code);
            $due[] = ['showtimeId' => $fixture['showtimeId'], 'code' => $code];
        }
        $fault = $this->failNextCommitOnAppConnection();

        $exit = Artisan::call('cinema:expire-bookings');
        $output = Artisan::output();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString("[expire-bookings] Suất {$due[0]['showtimeId']} lỗi: " . BookingException::class, $output);
        $this->assertStringContainsString('expired_bookings=1 showtimes=2 failed=1', $output);
        $this->assertStringNotContainsString('injected commit failure', $output);
        $this->assertReconnectedToVerify($fault);
        $this->assertSame('pending_payment', $this->bookingByCode($due[0]['code'])['status']);
        $this->assertSame('expired', $this->bookingByCode($due[1]['code'])['status']);
    }

    /** Giá trị lớn nhất của mỗi tham số vẫn được nhận. */
    public function test_commands_accept_upper_bounds(): void
    {
        $this->assertNoForeignCandidate();
        foreach ([
            [['cinema:expire-holds', '--limit=1000'], 'expired_holds=0 showtimes=0'],
            [['cinema:expire-bookings', '--limit=1000'], 'expired_bookings=0 showtimes=0'],
            [['cinema:reconcile-payments', '--limit=20', '--budget=20'], 'claimed=0 queried=0 resolved=0 deferred=0 failed=0 skipped=0'],
        ] as [$command, $counters]) {
            $run = $this->runArtisan($command, ['CINEMA_APP_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32))]);
            $this->assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
            $this->assertSame($counters . "\n", $run['stdout']);
        }
    }

    /** @param list<string> $command */
    #[\PHPUnit\Framework\Attributes\DataProvider('badReconcileArguments')]
    public function testReconcileCommandRejectsArgumentsBeforeOpeningDatabase(array $command): void
    {
        // Host không tồn tại: nếu lệnh mở DB trước khi kiểm tham số thì mã thoát là 1.
        $run = $this->runArtisanWithoutDatabase($command);

        $this->assertSame(2, $run['exit'], $run['stdout'] . $run['stderr']);
        $this->assertSame('', $run['stdout']);
        $this->assertStringContainsString('[reconcile-payments] Dùng --limit=1..20 --budget=1..20.', $run['stderr']);
    }

    /** @return array<string,array{0:list<string>}> */
    public static function badReconcileArguments(): array
    {
        return [
            'limit too large' => [['cinema:reconcile-payments', '--limit=21']],
            'budget zero' => [['cinema:reconcile-payments', '--budget=0']],
            'budget too large' => [['cinema:reconcile-payments', '--budget=21']],
            'limit leading zero' => [['cinema:reconcile-payments', '--limit=05']],
        ];
    }

    public function test_command_error_prints_class_only(): void
    {
        $this->assertNoForeignCandidate();
        $run = $this->runArtisan(['cinema:reconcile-payments'], ['CINEMA_APP_KEYS' => 'k1:p10SECRETkey']);

        $this->assertSame(1, $run['exit'], $run['stdout'] . $run['stderr']);
        $this->assertSame('', $run['stdout']);
        // So nguyên stderr: thêm thông điệp của exception vào dòng này là đỏ.
        $this->assertSame(
            '[reconcile-payments] Lỗi đối soát: ' . TokenVaultException::class . "\n",
            $run['stderr']
        );
    }

    /** Lệnh chạy được khi không có APP_KEY, đúng với môi trường tiến trình nền tối thiểu. */
    public function test_reconcile_reports_counters_without_app_key(): void
    {
        $this->assertNoForeignCandidate();
        $run = $this->runArtisan(['cinema:reconcile-payments'], [
            'APP_KEY' => '',
            'CINEMA_APP_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32)),
        ]);

        $this->assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
        $this->assertStringContainsString("claimed=0 queried=0 resolved=0 deferred=0 failed=0 skipped=0\n", $run['stdout']);
    }

    /** Đường confirm qua app đã boot: đơn, vé và job email được commit cùng nhau. */
    public function test_reconcile_command_confirms_captured_attempt_with_mail_job(): void
    {
        $vault = TokenVault::fromKeySpec('k1:' . base64_encode(random_bytes(32)));
        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->method('provider')->willReturn('fake');
        $gateway->method('merchantAccountCode')->willReturn('FAKE');
        $gateway->method('protocolVersion')->willReturn('fake-v1');
        $gateway->method('query')->willReturnCallback(static fn (): QueryResult => new QueryResult('captured', 75000, []));
        $config = ['enabled_providers' => ['fake'], 'fake' => ['secret' => 'p10-confirm-secret']];
        $fixture = $this->makeFixture();
        $sessionId = $this->makeSession();
        $holdCode = $this->holdFor($sessionId, $fixture['showtimeId'], [$fixture['seats'][0]]);
        $connection = LaravelConnection::on($this->pdo);
        $code = (new BookingService($connection))->createFromHold(
            $sessionId,
            null,
            $holdCode,
            ['name' => 'Khách đối soát', 'email' => 'guest-0a1b2c3d4e5f@example.com']
        )['code'];
        $payment = (new PaymentService($connection, PaymentGatewayRegistry::fromConfig($config, 'test'), $vault))
            ->startAttempt($code, 'fake', null, $sessionId);
        // Attempt mới hơn 60 giây chưa tới lượt đối soát.
        $this->pdo->prepare('UPDATE payment_transactions SET created_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 61 SECOND) WHERE public_code=?')
            ->execute([$payment['paymentCode']]);
        $this->assertAppDatabaseIsVerify();
        $this->assertNoForeignCandidate();
        $this->app->instance(PaymentGatewayRegistry::class, PaymentGatewayRegistry::fromConfig($config, 'test', ['fake' => $gateway]));
        $this->app->instance(TokenVault::class, $vault);

        $exit = Artisan::call('cinema:reconcile-payments');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('claimed=1 queried=1 resolved=1 deferred=0 failed=0 skipped=0', $output);
        $booking = $this->bookingByCode($code);
        $this->assertSame('confirmed', $booking['status']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM tickets WHERE booking_id=' . (int) $booking['id'])->fetchColumn());
        $jobs = BookingMailJobs::of($this->pdo, (int) $booking['id']);
        $this->assertCount(1, $jobs);
        $this->assertSame($code, BookingMailJobs::data($vault, $jobs[0]['job'])['bookingCode']);
    }

    /**
     * Connection của app (và mọi lần nối lại sau lỗi, theo cùng cấu hình) phải trỏ đúng DB verify trước khi
     * chạy job trong process test.
     */
    private function assertAppDatabaseIsVerify(): void
    {
        $this->assertFalse($this->app->configurationIsCached(), 'Cache cấu hình có thể trỏ sang DB khác.');
        DB::reconnect();
        VerifyDatabaseIdentity::assert(DB::connection()->getPdo());
    }

    /** Connection của app dùng PDO tiêm lỗi: commit đầu tiên (suất có id nhỏ hơn) rollback rồi ném lỗi. */
    private function failNextCommitOnAppConnection(): FaultInjectingPdo
    {
        $this->assertAppDatabaseIsVerify();
        $this->assertNoForeignCandidate();
        $fault = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('CINEMA_DB_HOST') ?: 'db',
                getenv('CINEMA_DB_PORT') ?: '3306', getenv('CINEMA_DB_NAME')),
            (string) getenv('CINEMA_DB_USER'),
            (string) getenv('CINEMA_DB_PASSWORD')
        );
        $fault->exec("SET time_zone = '+00:00'");
        VerifyDatabaseIdentity::assert($fault);
        $fault->failNextCommit('rollback_then_throw');
        DB::connection()->setPdo($fault)->setReadPdo($fault);
        // Kiểm đích ngay khi nối lại, trước mọi câu lệnh của suất kế; sai đích thì suất kế lỗi, không ghi.
        $this->reconnected = [];
        DB::connection()->setReconnector(function (Connection $connection): void {
            DB::reconnect($connection->getNameWithReadWriteType());
            VerifyDatabaseIdentity::assert($connection->getPdo());
            $this->reconnected[] = $connection->getPdo();
        });

        return $fault;
    }

    /** PDO đang dùng là PDO nối lại sau lỗi và đã qua kiểm danh tính trước khi dùng. */
    private function assertReconnectedToVerify(FaultInjectingPdo $fault): void
    {
        $this->assertCount(1, $this->reconnected, 'Connection hỏng phải bị bỏ và nối lại đúng một lần.');
        $this->assertNotSame($fault, $this->reconnected[0]);
        $this->assertSame($this->reconnected[0], DB::connection()->getPdo());
    }
}
