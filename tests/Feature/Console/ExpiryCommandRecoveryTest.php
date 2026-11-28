<?php

declare(strict_types=1);

namespace App\Tests\Feature\Console;

use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\HoldException;
use App\Services\HoldService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\ArtisanProcessTrait;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\ForeignCandidateGuard;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Lỗi của ba lệnh định kỳ: suất kế vẫn chạy, tham số bị chặn trước DB, stderr không lộ thông điệp lỗi. */
final class ExpiryCommandRecoveryTest extends TestCase
{
    use BookingFixtureTrait;
    use ArtisanProcessTrait;
    use ForeignCandidateGuard;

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
        $this->assertNotSame($fault, DB::connection()->getPdo(), 'Connection hỏng phải bị bỏ và nối lại.');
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
        $this->assertNotSame($fault, DB::connection()->getPdo(), 'Connection hỏng phải bị bỏ và nối lại.');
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
            [['cinema:reconcile-payments', '--limit=20', '--budget=20'], 'claimed=0 queried=0 resolved=0 deferred=0 failed=0'],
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
        $this->assertStringContainsString(
            '[reconcile-payments] Lỗi đối soát: App\Services\Crypto\TokenVaultException',
            $run['stderr']
        );
        $this->assertStringNotContainsString('p10SECRETkey', $run['stdout'] . $run['stderr']);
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
        $this->assertStringContainsString("claimed=0 queried=0 resolved=0 deferred=0 failed=0\n", $run['stdout']);
    }

    /** Connection của app dùng PDO tiêm lỗi: commit đầu tiên (suất có id nhỏ hơn) rollback rồi ném lỗi. */
    private function failNextCommitOnAppConnection(): FaultInjectingPdo
    {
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

        return $fault;
    }
}
