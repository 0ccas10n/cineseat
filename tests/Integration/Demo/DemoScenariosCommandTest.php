<?php

declare(strict_types=1);

namespace App\Tests\Integration\Demo;

use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * `cinema:demo-scenarios` trên DB verify: đơn đã trả có vé theo số ghế, thư lỗi nằm trong `failed_jobs`, thu tiền muộn
 * có review và yêu cầu hoàn; chạy lại không tạo thêm. Cần `cinema:demo-seed` chạy trước trong chính test.
 */
final class DemoScenariosCommandTest extends TestCase
{
    use DemoCleanupTrait;

    private const DATABASE = 'cinema_booking_test';

    /** @var array<string,int> */
    private array $before = [];
    private string|false $oldEnvironment = false;
    private string|false $oldPassword = false;

    protected function setUp(): void
    {
        parent::setUp();
        VerifyDatabaseIdentity::assert(DB::connection()->getPdo());
        $this->assertSame(0, $this->demoRowCount(), 'DB verify đã có dữ liệu demo; dừng để không xóa nhầm.');
        $this->demoPurgeAllowed = true;
        $this->before = $this->tableCounts();
        $this->oldEnvironment = getenv('CINEMA_APP_ENV');
        $this->oldPassword = getenv('CINEMA_DEMO_PASSWORD');
        putenv('CINEMA_APP_ENV=test');
        putenv('CINEMA_DEMO_PASSWORD=demo-pass-for-tests');
        // Verify không có khóa ứng dụng; vé và thư cần TokenVault.
        config(['cinema.app.app_keys' => 'k1:' . base64_encode(random_bytes(32))]);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->demoPurgeAllowed) {
                $this->purgeDemoRows();
                $this->assertSame($this->before, $this->tableCounts(), 'Dọn demo phải đưa số dòng về như trước test.');
            }
        } finally {
            $this->restoreEnv('CINEMA_APP_ENV', $this->oldEnvironment);
            $this->restoreEnv('CINEMA_DEMO_PASSWORD', $this->oldPassword);
            parent::tearDown();
        }
    }

    public function test_refuses_before_seed_and_on_wrong_database(): void
    {
        putenv('CINEMA_DEMO_PASSWORD');
        $this->assertSame(2, Artisan::call('cinema:demo-scenarios', ['--database' => self::DATABASE]));
        putenv('CINEMA_DEMO_PASSWORD=demo-pass-for-tests');

        $this->assertSame(1, Artisan::call('cinema:demo-scenarios', ['--database' => self::DATABASE]));
        $this->assertStringContainsString('cinema:demo-seed', Artisan::output());
        $this->assertSame(1, Artisan::call('cinema:demo-scenarios', ['--database' => 'cinema_booking']));
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM bookings WHERE customer_email LIKE \'%@demo.test\''));
    }

    public function test_scenarios_build_paid_failed_mail_and_late_capture_and_rerun_changes_nothing(): void
    {
        $this->assertSame(0, Artisan::call('cinema:demo-seed', ['--database' => self::DATABASE]), Artisan::output());
        $exit = Artisan::call('cinema:demo-scenarios', ['--database' => self::DATABASE]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('paid: created', $output);
        $this->assertStringContainsString('failed_mail: created', $output);
        $this->assertStringContainsString('late_capture: created', $output);
        $after = $this->tableCounts();

        // Đơn đã trả: confirmed, hai ghế, mỗi ghế một vé, có combo.
        $paid = $this->booking('khach.a@demo.test', 'confirmed');
        $this->assertSame(2, $this->scalar("SELECT COUNT(*) FROM booking_items WHERE booking_id = {$paid}"));
        $this->assertSame(2, $this->scalar("SELECT COUNT(*) FROM tickets WHERE booking_id = {$paid}"));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM booking_concessions WHERE booking_id = {$paid}"));

        // Đơn khách B đã trả với ba vé; mail của nó ở failed_jobs (worker không chạy trong verify) và thử lại được.
        $second = $this->booking('khach.b@demo.test', 'confirmed');
        $this->assertSame(3, $this->scalar("SELECT COUNT(*) FROM tickets WHERE booking_id = {$second}"));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM failed_jobs WHERE REPLACE(payload, '\\\\', '') LIKE '%bookingId\";i:{$second};%'"));

        // Thu tiền muộn: đơn đã hủy, có review mở và yêu cầu hoàn tiền; không có vé.
        $late = $this->booking('khach.a@demo.test', 'cancelled');
        $this->assertSame(0, $this->scalar("SELECT COUNT(*) FROM tickets WHERE booking_id = {$late}"));
        $transaction = "(SELECT id FROM payment_transactions WHERE booking_id = {$late})";
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM payment_reviews WHERE status = 'open' AND transaction_id IN {$transaction}"));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM refunds WHERE status = 'requested' AND transaction_id IN {$transaction}"));

        $exit = Artisan::call('cinema:demo-scenarios', ['--database' => self::DATABASE]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertSame(3, substr_count($output, 'skipped'), $output);
        $this->assertSame($after, $this->tableCounts(), 'Chạy lại không được đổi số dòng.');
    }

    private function booking(string $email, string $status): int
    {
        $id = DB::table('bookings')->join('users', 'users.id', '=', 'bookings.user_id')
            ->where('users.email', $email)->where('bookings.status', $status)->value('bookings.id');
        $this->assertNotNull($id, "{$email} {$status}");

        return (int) $id;
    }
}
