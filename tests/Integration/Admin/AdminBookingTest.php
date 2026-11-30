<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Services\BookingService;
use App\Tests\Integration\Payment\RefundFixtureTrait;
use App\Tests\Support\LaravelConnection;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Danh sách và chi tiết đơn đặt vé của quản trị (M7 D13): lọc chính xác, không trả bí mật.
 *
 * @group integration
 */
final class AdminBookingTest extends TestCase
{
    use AdminApiFixtureTrait;
    use RefundFixtureTrait;

    private const LIST_PATH = '/api/admin/bookings';
    private const DETAIL_PATH = '/api/admin/bookings/detail';

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownRefundFixture('AdminBookingTest');
    }

    public function testListFiltersByEachCriterion(): void
    {
        $won = $this->confirmed();
        $closed = $this->attempt();
        $this->cancel($closed);

        $this->assertSame([$won['bookingCode']], $this->codes(['q' => $won['bookingCode']]));
        $this->assertSame([$closed['bookingCode']], $this->codes(['q' => $this->email($closed)]));
        $this->assertSame([$closed['bookingCode']], $this->codes(['q' => '  ' . $closed['bookingCode'] . ' ']));
        $this->assertSame([$won['bookingCode']], $this->codes(['showtime_id' => (string) $won['showtimeId']]));
        $this->assertSame([$closed['bookingCode']],
            $this->codes(['showtime_id' => (string) $closed['showtimeId'], 'status' => 'cancelled']));
        $this->assertSame([], $this->codes(['showtime_id' => (string) $closed['showtimeId'], 'status' => 'confirmed']));
        // Form lọc gửi trường rỗng như không lọc.
        $this->assertSame([$won['bookingCode']],
            $this->codes(['q' => $won['bookingCode'], 'status' => '', 'showtime_id' => '']));

        [$row] = $this->ok($this->get(self::LIST_PATH, ['q' => $won['bookingCode']]))['items'];
        $this->assertSame(
            [$won['bookingCode'], 'confirmed', 'Khách booking test', $this->email($won), 75000, 1, $won['showtimeId']],
            [$row['code'], $row['status'], $row['customer_name'], $row['customer_email'], $row['total_vnd'],
                $row['seat_count'], $row['showtime']['id']]
        );
        $this->assertStringStartsWith(self::PREFIX . 'show-', $row['showtime']['movie_title']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $row['created_at']);
        $this->assertMatchesRegularExpression('/Z\z/', $row['showtime']['starts_at']);
    }

    public function testListIsNewestFirstAndPaged(): void
    {
        $first = $this->attempt();
        $this->cancel($first);
        $hold = $this->holdFor($first['customer']['sessionId'], $first['showtimeId'],
            [$this->secondSeat($first['showtimeId'])]);
        $second = (new BookingService(LaravelConnection::on($this->pdo)))
            ->createFromHold($first['customer']['sessionId'], $first['customer']['userId'], $hold)['code'];
        $q = ['q' => $this->email($first)];

        $all = $this->ok($this->get(self::LIST_PATH, $q));
        $this->assertSame([$second, $first['bookingCode']], array_column($all['items'], 'code'));
        $this->assertSame(['page' => 1, 'per_page' => 20, 'has_more' => false], $all['pagination']);
        $one = $this->ok($this->get(self::LIST_PATH, $q + ['per_page' => '1']));
        $this->assertSame([[$second], true], [array_column($one['items'], 'code'), $one['pagination']['has_more']]);
        $this->assertSame([$first['bookingCode']], $this->codes($q + ['per_page' => '1', 'page' => '2']));
    }

    public function testPartialQueryDoesNotMatch(): void
    {
        $fx = $this->attempt();
        $email = $this->email($fx);

        foreach ([substr($fx['bookingCode'], 0, 12), substr($email, 0, -4), '%', $fx['bookingCode'] . '%'] as $q) {
            $this->assertSame([], $this->codes(['q' => $q, 'showtime_id' => (string) $fx['showtimeId']]), $q);
        }
    }

    /** Collation của cột bỏ qua dấu: tìm "chính xác" thì email khác dấu là email khác; hoa thường vẫn khớp. */
    public function testAccentedQueryIsAnotherEmail(): void
    {
        $fx = $this->attempt();
        $tag = bin2hex(random_bytes(6));
        $this->pdo->prepare('UPDATE bookings SET customer_email = ? WHERE id = ?')
            ->execute(["lan-{$tag}@example.com", $fx['booking_id']]);

        $this->assertSame([$fx['bookingCode']], $this->codes(['q' => "LAN-{$tag}@example.com"]));
        $this->assertSame([], $this->codes(['q' => "l\u{e1}n-{$tag}@example.com"]));
    }

    public function testDetailShowsOrderPaymentsAndTickets(): void
    {
        $fx = $this->confirmed();

        $detail = $this->ok($this->get(self::DETAIL_PATH, ['code' => $fx['bookingCode']]));

        $booking = $detail['booking'];
        $this->assertSame(
            [$fx['bookingCode'], 'confirmed', 75000, 0, 75000, $this->email($fx), $fx['showtimeId']],
            [$booking['code'], $booking['status'], $booking['subtotal_vnd'], $booking['discount_vnd'],
                $booking['total_vnd'], $booking['customer_email'], $booking['showtime']['id']]
        );
        $this->assertStringStartsWith('Room ', $booking['showtime']['room_name']);
        $this->assertSame('Hold Test', $booking['showtime']['cinema_name']);
        $this->assertNotNull($booking['confirmed_at']);
        $this->assertSame([['seat_code' => 'A1', 'seat_type' => 'Ghế hold test', 'final_price_vnd' => 75000]],
            array_map(static fn (array $item): array => [
                'seat_code' => $item['seat_code'], 'seat_type' => $item['seat_type'],
                'final_price_vnd' => $item['final_price_vnd'],
            ], $detail['items']));
        [$payment] = $detail['payments'];
        $this->assertSame([$fx['id'], 'fake', 'succeeded', 75000, 75000, true],
            [$payment['attempt_id'], $payment['provider'], $payment['status'], $payment['amount_vnd'],
                $payment['captured_amount_vnd'], $payment['winning']]);
        [$ticket] = $detail['tickets'];
        $this->assertSame(['A1', 'issued', null], [$ticket['seat_code'], $ticket['state'], $ticket['checked_in_at']]);
        $this->assertSame([[], [], []], [$detail['concessions'], $detail['reviews'], $detail['refunds']]);
    }

    public function testDetailShowsConcessionsReviewsRefundsAndAudit(): void
    {
        $fx = $this->lateCapture();
        $concession = $this->seedConcession(['name' => 'Bắp <b>', 'price_vnd' => 20000]);
        $this->pdo->prepare('INSERT INTO booking_concessions (booking_id, concession_id, sku_snapshot, name_snapshot,
                quantity, unit_price_vnd, line_total_vnd, created_at, updated_at)
            VALUES (?, ?, ?, ?, 2, 20000, 40000, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))')
            ->execute([$fx['booking_id'], $concession, 'sku-detail', 'Bắp <b>']);
        $ledger = new \App\Services\Payment\RefundLedger(LaravelConnection::on($this->pdo));
        $ledger->approve($fx['refund'], 1, $this->actor);

        $detail = $this->ok($this->get(self::DETAIL_PATH, ['code' => $fx['bookingCode']]));

        $this->assertSame([['sku' => 'sku-detail', 'name' => 'Bắp <b>', 'quantity' => 2, 'unit_price_vnd' => 20000,
            'line_total_vnd' => 40000]], $detail['concessions']);
        [$review] = $detail['reviews'];
        $this->assertSame([$fx['review'], $fx['id'], 'late_capture', 'refund_required'],
            [$review['id'], $review['attempt_id'], $review['reason'], $review['status']]);
        [$refund] = $detail['refunds'];
        $this->assertSame([$fx['id'], 75000, 'approved'], [$refund['attempt_id'], $refund['amount_vnd'], $refund['status']]);
        $actions = array_column($detail['audit'], 'action');
        $this->assertContains('refund.approved', $actions);
        $this->assertSame([$this->actor->userId], array_values(array_unique(array_column(array_filter(
            $detail['audit'],
            static fn (array $row): bool => $row['action'] === 'refund.approved'
        ), 'actor_user_id'))));
    }

    public function testResponsesCarryNoSecrets(): void
    {
        $fx = $this->confirmed();

        $bodies = $this->get(self::DETAIL_PATH, ['code' => $fx['bookingCode']])->getBody()
            . $this->get(self::LIST_PATH, ['q' => $fx['bookingCode']])->getBody();

        foreach (['qr_', 'token', 'payment_url', 'ciphertext', 'key_id', 'request_id', 'evidence', 'after'] as $secret) {
            $this->assertStringNotContainsString($secret, $bodies, $secret);
        }
    }

    #[DataProvider('badRequests')]
    public function testBadInputRejected(string $path, array $query, int $status, string $error): void
    {
        $this->assertError($status, $error, $this->get($path, $query));
    }

    public static function badRequests(): array
    {
        return [
            'trạng thái lạ' => [self::LIST_PATH, ['status' => 'paid'], 400, 'invalid_request'],
            'suất 0' => [self::LIST_PATH, ['showtime_id' => '0'], 400, 'invalid_request'],
            'q là mảng' => [self::LIST_PATH, ['q' => ['a']], 400, 'invalid_request'],
            'q quá dài' => [self::LIST_PATH, ['q' => str_repeat('a', 255)], 400, 'invalid_request'],
            'q không phải UTF-8' => [self::LIST_PATH, ['q' => "\xff\xfe"], 400, 'invalid_request'],
            'trang 0' => [self::LIST_PATH, ['page' => '0'], 400, 'invalid_request'],
            'thiếu mã' => [self::DETAIL_PATH, [], 400, 'invalid_request'],
            'mã sai ký tự' => [self::DETAIL_PATH, ['code' => 'a b'], 400, 'invalid_request'],
            'mã quá dài' => [self::DETAIL_PATH, ['code' => str_repeat('a', 49)], 400, 'invalid_request'],
            'mã lạ' => [self::DETAIL_PATH, ['code' => 'khong-co-don-nay'], 404, 'booking_not_found'],
        ];
    }

    public function testCustomerAndStaffForbidden(): void
    {
        $customer = $this->account('customer');
        $staff = $this->account('staff');
        foreach ([self::LIST_PATH => [], self::DETAIL_PATH => ['code' => 'x']] as $path => $query) {
            $this->assertSame(403, $this->get($path, $query, $customer)->getStatus(), $path);
            $this->assertSame(403, $this->get($path, $query, $staff)->getStatus(), $path);
            $this->assertSame(401, $this->guest($path)->getStatus(), $path);
        }
    }

    public function testPageShellForAdminOnly(): void
    {
        $guest = $this->guest('/admin/bookings');
        $this->assertSame([302, '/login'], [$guest->getStatus(), $guest->getHeaders()['Location'] ?? null]);
        foreach (['customer', 'staff'] as $role) {
            $response = $this->get('/admin/bookings', [], $this->account($role));
            $this->assertSame(403, $response->getStatus(), $role);
            $this->assertStringNotContainsString('admin-bookings.js', $response->getBody());
            $this->assertStringNotContainsString('href="/admin', $response->getBody());
        }

        $response = $this->get('/admin/bookings');

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $root = $xpath->query('//*[@id="admin-bookings"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('/api/admin/bookings', $root->getAttribute('data-list-api'));
        $this->assertSame('/api/admin/bookings/detail', $root->getAttribute('data-detail-api'));
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-bookings.js"]')->length);
        $this->assertSame(1, $xpath->query('//nav//a[@href="/admin"]')->length);
    }

    /** @param array<string,string> $query @return list<string> */
    private function codes(array $query): array
    {
        return array_column($this->ok($this->get(self::LIST_PATH, $query))['items'], 'code');
    }

    private function email(array $fx): string
    {
        return (string) $this->one('SELECT email FROM users WHERE id = ?', $fx['customer']['userId'])['email'];
    }

    private function secondSeat(int $showtimeId): int
    {
        return (int) $this->one('SELECT seat_id FROM showtime_seats WHERE showtime_id = ? ORDER BY seat_id LIMIT 1, 1',
            $showtimeId)['seat_id'];
    }
}
