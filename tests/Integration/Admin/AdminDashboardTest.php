<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Services\Payment\RefundLedger;
use App\Tests\Integration\Payment\RefundFixtureTrait;
use App\Tests\Support\LaravelConnection;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Số liệu tổng quan (M7 D12): theo một rạp và một ngày giờ rạp; doanh thu chỉ trừ khoản đã hoàn thật.
 *
 * @group integration
 */
final class AdminDashboardTest extends TestCase
{
    use AdminApiFixtureTrait;
    use RefundFixtureTrait;

    private const PATH = '/api/admin/dashboard';
    /** Ngày cố định trong quá khứ: không đơn thật hay đơn của test khác nào rơi vào đây. */
    private const DAY = '2021-03-09';
    private const NEXT_DAY = '2021-03-10';

    /** @var list<string> */
    private array $failedUuids = [];

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo->inTransaction()) {
            foreach ($this->failedUuids as $uuid) {
                $this->pdo->prepare('DELETE FROM failed_jobs WHERE uuid = ?')->execute([$uuid]);
            }
        }
        $this->tearDownRefundFixture('AdminDashboardTest');
    }

    public function testConfirmedBookingCountsOnItsDay(): void
    {
        $fx = $this->confirmed();
        $this->happenedAt($fx, self::DAY . ' 05:00:00');

        $this->assertSame([1, 1, 75000, 0, 75000], $this->money($this->cinemaOf($fx), self::DAY));
    }

    public function testRequestedRefundDoesNotReduceNet(): void
    {
        $fx = $this->lateCapture();
        $this->happenedAt($fx, self::DAY . ' 05:00:00');
        $cinema = $this->cinemaOf($fx);

        $this->assertSame([0, 0, 75000, 0, 75000], $this->money($cinema, self::DAY));
        $this->ledger()->approve($fx['refund'], 1, $this->actor);
        $this->assertSame([0, 0, 75000, 0, 75000], $this->money($cinema, self::DAY), 'Đã duyệt chưa phải đã hoàn.');
    }

    public function testSucceededRefundCountsOnRefundDay(): void
    {
        $fx = $this->lateCapture();
        $this->happenedAt($fx, self::DAY . ' 05:00:00');
        $this->succeed($fx['refund'], self::NEXT_DAY . ' 05:00:00');
        $cinema = $this->cinemaOf($fx);

        $this->assertSame([0, 0, 75000, 0, 75000], $this->money($cinema, self::DAY));
        $this->assertSame([0, 0, 0, 75000, -75000], $this->money($cinema, self::NEXT_DAY));
    }

    /** Khoản thu bù trừ có review và dòng hoàn: tiền thu vẫn chỉ tính một lần, hoàn trả về 0. */
    public function testCompensationCaptureCountedOnce(): void
    {
        $fx = $this->lateCapture();
        $this->happenedAt($fx, self::DAY . ' 05:00:00');
        $this->forceRequested($fx['id'], 75000, $fx['review']);
        $this->succeed($fx['refund'], self::DAY . ' 06:00:00');

        $this->assertSame([0, 0, 75000, 75000, 0], $this->money($this->cinemaOf($fx), self::DAY));
    }

    public function testDayBoundaryFollowsCinemaTimezone(): void
    {
        $fx = $this->confirmed();
        $cinema = $this->cinemaOf($fx);

        // 16:59:59.999999Z là 23:59:59 ngày 09 ở Asia/Ho_Chi_Minh.
        $this->happenedAt($fx, self::DAY . ' 16:59:59.999999');
        $this->assertSame([1, 1, 75000, 0, 75000], $this->money($cinema, self::DAY));
        $this->assertSame([0, 0, 0, 0, 0], $this->money($cinema, self::NEXT_DAY));

        $this->happenedAt($fx, self::DAY . ' 17:00:00.000000');
        $this->assertSame([0, 0, 0, 0, 0], $this->money($cinema, self::DAY));
        $this->assertSame([1, 1, 75000, 0, 75000], $this->money($cinema, self::NEXT_DAY));

        $this->pdo->prepare("UPDATE cinemas SET timezone = 'UTC' WHERE id = ?")->execute([$cinema]);
        $this->assertSame([1, 1, 75000, 0, 75000], $this->money($cinema, self::DAY));
    }

    /** Múi giờ đổi giờ đúng nửa đêm: 14/03/2021 ở Havana bắt đầu lúc 01:00, ngày 15 vẫn bắt đầu lúc 00:00. */
    public function testMidnightClockChangeKeepsNextDaySeparate(): void
    {
        $fx = $this->confirmed();
        $cinema = $this->cinemaOf($fx);
        $this->pdo->prepare("UPDATE cinemas SET timezone = 'America/Havana' WHERE id = ?")->execute([$cinema]);
        // 04:30Z là 00:30 ngày 15 (UTC-4).
        $this->happenedAt($fx, '2021-03-15 04:30:00');

        $this->assertSame([0, 0, 0, 0, 0], $this->money($cinema, '2021-03-14'));
        $this->assertSame([1, 1, 75000, 0, 75000], $this->money($cinema, '2021-03-15'));
    }

    public function testSummaryCountsShowtimesAndFillForTheCinemaDay(): void
    {
        $today = $this->confirmed();
        $cinema = $this->cinemaOf($today);
        // 16:59:59Z là 23:59:59 giờ rạp: vẫn thuộc ngày DAY.
        $this->showtimeStartsAt($today, self::DAY . ' 16:59:59');
        $this->pdo->prepare("UPDATE showtime_seats SET status = 'blocked' WHERE showtime_id = ? AND status = 'available'
            ORDER BY seat_id LIMIT 1")->execute([$today['showtimeId']]);
        $seats = $this->one("SELECT SUM(status <> 'blocked') AS capacity, SUM(status = 'sold') AS sold
            FROM showtime_seats WHERE showtime_id = ?", $today['showtimeId']);
        $this->assertGreaterThan(0, (int) $seats['sold']);

        $summary = $this->summary($cinema, self::DAY);

        $this->assertSame([1, (int) $seats['capacity'], (int) $seats['sold']],
            [$summary['showtimes_count'], $summary['seats_capacity'], $summary['seats_sold']]);
        $counts = fn (): array => array_values(array_intersect_key($this->summary($cinema, self::DAY),
            array_flip(['showtimes_count', 'seats_capacity', 'seats_sold'])));
        $this->showtimeStartsAt($today, self::DAY . ' 17:00:00');
        $this->assertSame([0, 0, 0], $counts(), 'Suất bắt đầu sang ngày kế giờ rạp không tính.');
        $this->showtimeStartsAt($today, self::DAY . ' 05:00:00');
        $this->pdo->prepare("UPDATE showtimes SET status = 'cancelled' WHERE id = ?")->execute([$today['showtimeId']]);
        $this->assertSame([0, 0, 0], $counts(), 'Suất đã hủy không tính.');
    }

    public function testTrendReturnsSevenDaysOldestFirstWithZeros(): void
    {
        $fx = $this->confirmed();
        $this->happenedAt($fx, self::DAY . ' 05:00:00');

        $trend = $this->ok($this->get(self::PATH, ['cinema_id' => (string) $this->cinemaOf($fx), 'date' => '2021-03-15']))['trend'];

        $this->assertSame(['2021-03-09', '2021-03-10', '2021-03-11', '2021-03-12', '2021-03-13', '2021-03-14', '2021-03-15'],
            array_column($trend, 'date'));
        $this->assertSame([75000, 0, 0, 0, 0, 0, 0], array_column($trend, 'net_vnd'));
        $this->assertSame([1, 0, 0, 0, 0, 0, 0], array_column($trend, 'tickets_sold'));
    }

    public function testTrendUsesCinemaLocalDayBoundary(): void
    {
        $fx = $this->confirmed();
        // 16:59:59Z là 23:59:59 ngày 09 ở Asia/Ho_Chi_Minh.
        $this->happenedAt($fx, self::DAY . ' 16:59:59.999999');

        $trend = $this->ok($this->get(self::PATH, ['cinema_id' => (string) $this->cinemaOf($fx), 'date' => self::NEXT_DAY]))['trend'];

        $this->assertSame([self::DAY => 75000, self::NEXT_DAY => 0],
            array_slice(array_column($trend, 'net_vnd', 'date'), 5, 2, true));
    }

    public function testOtherCinemaExcluded(): void
    {
        $mine = $this->confirmed();
        $other = $this->confirmed();
        $this->happenedAt($mine, self::DAY . ' 05:00:00');
        $this->happenedAt($other, self::DAY . ' 05:00:00');

        $this->assertSame([1, 1, 75000, 0, 75000], $this->money($this->cinemaOf($mine), self::DAY));
    }

    public function testSystemCountsAreCurrentAndNotPerCinema(): void
    {
        $mine = $this->confirmed();
        $cinema = $this->cinemaOf($mine);
        $before = $this->summary($cinema, self::DAY);

        // Lượt có cả review mở lẫn `manual_review` chỉ đếm một lần.
        $this->lateCapture();
        $uuid = '00000000-m7db-' . bin2hex(random_bytes(8));
        $this->failedUuids[] = $uuid;
        $this->pdo->prepare("INSERT INTO failed_jobs (uuid, connection, queue, payload, exception, failed_at)
            VALUES (?, 'database', 'default', '{}', 'x', UTC_TIMESTAMP())")->execute([$uuid]);

        $after = $this->summary($cinema, self::DAY);
        $this->assertSame([1, 1, 1], [
            $after['open_reviews'] - $before['open_reviews'],
            $after['attention_attempts'] - $before['attention_attempts'],
            $after['failed_mails'] - $before['failed_mails'],
        ]);
    }

    public function testDefaultsToFirstCinemaAndTodayThere(): void
    {
        $this->confirmed();
        $first = $this->one('SELECT id, name, timezone FROM cinemas WHERE id >= ? ORDER BY id LIMIT 1', 0);

        $body = $this->ok($this->get(self::PATH));

        $this->assertSame((int) $first['id'], $body['cinema_id']);
        $this->assertSame((new \DateTimeImmutable('now', new \DateTimeZone($first['timezone'])))->format('Y-m-d'), $body['date']);
        $this->assertContains(['id' => (int) $first['id'], 'name' => $first['name'], 'timezone' => $first['timezone']],
            $body['cinemas']);
        $this->assertSame(['bookings_confirmed', 'tickets_sold', 'gross_captured_vnd', 'refunded_vnd', 'net_vnd',
            'open_reviews', 'attention_attempts', 'failed_mails', 'showtimes_count', 'seats_capacity', 'seats_sold'],
            array_keys($body['summary']));
        $this->assertCount(7, $body['trend']);
        $this->assertSame([$body['date'], $body['summary']['net_vnd'], $body['summary']['tickets_sold']],
            array_values($body['trend'][6]), 'Cột cuối khớp đúng số của thẻ.');
    }

    #[DataProvider('badRequests')]
    public function testBadInputRejected(array $query, int $status, string $error): void
    {
        $this->assertError($status, $error, $this->get(self::PATH, $query));
    }

    public static function badRequests(): array
    {
        return [
            'ngày không có' => [['date' => '2026-02-30'], 400, 'invalid_request'],
            'ngày thiếu số 0' => [['date' => '2026-3-1'], 400, 'invalid_request'],
            'ngày chữ' => [['date' => 'today'], 400, 'invalid_request'],
            'năm ngoài miền' => [['date' => '9999-12-31'], 400, 'invalid_request'],
            'ngày là mảng' => [['date' => ['x']], 400, 'invalid_request'],
            'rạp 0' => [['cinema_id' => '0'], 400, 'invalid_request'],
            'rạp lạ' => [['cinema_id' => '999999999'], 404, 'cinema_not_found'],
        ];
    }

    public function testCustomerAndStaffForbidden(): void
    {
        foreach (['customer', 'staff'] as $role) {
            $account = $this->account($role);
            $this->assertSame(403, $this->get(self::PATH, [], $account)->getStatus(), $role);
            $page = $this->get('/admin', [], $account);
            $this->assertSame(403, $page->getStatus(), $role);
            $this->assertStringNotContainsString('admin-dashboard.js', $page->getBody());
            $this->assertStringNotContainsString('href="/admin', $page->getBody());
        }
        $this->assertSame(401, $this->guest(self::PATH)->getStatus());
        $this->assertSame(302, $this->guest('/admin')->getStatus());
    }

    public function testPageShellHasMenuOfAdminPages(): void
    {
        $response = $this->get('/admin');

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $this->assertSame('/api/admin/dashboard',
            $xpath->query('//*[@id="admin-dashboard"]')->item(0)?->getAttribute('data-api'));
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-dashboard.js"]')->length);
        $this->assertSame('/api/admin/bookings?per_page=8',
            $xpath->query('//*[@id="admin-dashboard"]')->item(0)?->getAttribute('data-recent-api'));
        // Menu các trang nằm ở sidebar, trang tổng quan không lặp lại.
        $menu = [];
        foreach ($xpath->query('//nav[@aria-label="Menu quản trị"]//a') as $link) {
            $menu[] = $link->getAttribute('href');
        }
        $this->assertSame(['/admin', '/admin/movies', '/admin/showtimes', '/admin/rooms', '/admin/bookings',
            '/admin/payments', '/admin/price-rules', '/admin/concessions', '/staff/checkin', '/admin/failed-mails',
            '/admin/audit-logs'], $menu);
        $this->assertSame('page', $xpath->query('//nav//a[@href="/admin"]')->item(0)?->getAttribute('aria-current'));
        $this->assertSame(0, $xpath->query('//*[@id="admin-menu"]')->length);
    }

    private function ledger(): RefundLedger
    {
        return new RefundLedger(LaravelConnection::on($this->pdo));
    }

    /** Dời mọi mốc "đã xảy ra" của đơn về cùng một thời điểm UTC. */
    private function happenedAt(array $fx, string $utc): void
    {
        $this->pdo->prepare('UPDATE payment_transactions SET captured_observed_at = ?
            WHERE id = ? AND captured_observed_at IS NOT NULL')->execute([$utc, $fx['id']]);
        $this->pdo->prepare('UPDATE bookings SET confirmed_at = ? WHERE id = ? AND confirmed_at IS NOT NULL')
            ->execute([$utc, $fx['booking_id']]);
        $this->pdo->prepare('UPDATE tickets SET issued_at = ? WHERE booking_id = ?')->execute([$utc, $fx['booking_id']]);
    }

    private function succeed(int $refundId, string $refundedAtUtc): void
    {
        $ledger = $this->ledger();
        $ledger->approve($refundId, 1, $this->actor);
        $ledger->markProcessing($refundId, 2, $this->actor);
        $ledger->recordResult($refundId, 3, 'succeeded', 'FT-' . $refundId, 'sao kê ' . $refundId, $refundedAtUtc,
            $this->actor);
    }

    /** Dời suất của đơn sang mốc UTC khác, giữ khoảng cách các mốc liên quan. */
    private function showtimeStartsAt(array $fx, string $utc): void
    {
        $this->pdo->prepare('UPDATE showtimes SET sales_open_at = DATE_SUB(?, INTERVAL 1 DAY), sales_close_at = ?,
                starts_at = ?, ends_at = DATE_ADD(?, INTERVAL 2 HOUR), occupied_until = DATE_ADD(?, INTERVAL 150 MINUTE)
            WHERE id = ?')->execute([$utc, $utc, $utc, $utc, $utc, $fx['showtimeId']]);
    }

    private function cinemaOf(array $fx): int
    {
        return (int) $this->one('SELECT r.cinema_id AS id FROM showtimes s JOIN rooms r ON r.id = s.room_id WHERE s.id = ?',
            $fx['showtimeId'])['id'];
    }

    /** @return array<string,int> */
    private function summary(int $cinemaId, string $date): array
    {
        return $this->ok($this->get(self::PATH, ['cinema_id' => (string) $cinemaId, 'date' => $date]))['summary'];
    }

    /** @return list<int> [đơn xác nhận, vé, thu, hoàn, còn lại] */
    private function money(int $cinemaId, string $date): array
    {
        $summary = $this->summary($cinemaId, $date);

        return [$summary['bookings_confirmed'], $summary['tickets_sold'], $summary['gross_captured_vnd'],
            $summary['refunded_vnd'], $summary['net_vnd']];
    }
}
