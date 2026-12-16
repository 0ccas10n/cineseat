<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Integration\Payment\RefundFixtureTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lịch suất chiếu một ngày của một rạp (phòng × giờ) cho trang quản trị suất chiếu.
 *
 * @group integration
 */
final class AdminShowtimeDayTest extends TestCase
{
    use AdminApiFixtureTrait;
    use RefundFixtureTrait;

    private const PATH = '/api/admin/showtimes/day';
    /** Ngày cố định trong quá khứ; rạp của fixture là Asia/Ho_Chi_Minh (UTC+7). */
    private const DAY = '2021-03-09';

    /** @var list<int> suất thêm ngoài fixture, xóa trước khi fixture dọn phòng */
    private array $extraShowtimes = [];

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo->inTransaction() && $this->extraShowtimes !== []) {
            $marks = implode(',', array_fill(0, count($this->extraShowtimes), '?'));
            $this->pdo->prepare("DELETE FROM showtimes WHERE id IN ({$marks})")->execute($this->extraShowtimes);
        }
        $this->tearDownRefundFixture('AdminShowtimeDayTest');
    }

    public function testDayReturnsRoomsAndShowtimesOfCinemaDay(): void
    {
        $fx = $this->attempt();
        $this->startsAt($fx['showtimeId'], self::DAY . ' 05:00:00');
        $overlap = $this->copyShowtime($fx['showtimeId'], self::DAY . ' 06:00:00');
        // 01:59:59 ngày 10 giờ rạp: còn trong lưới tới 02:00; 02:00 thì không.
        $afterMidnight = $this->copyShowtime($fx['showtimeId'], '2021-03-09 18:59:59');
        $this->copyShowtime($fx['showtimeId'], '2021-03-09 19:00:00');
        $room = $this->one('SELECT r.id, r.code, r.name, r.cinema_id FROM showtimes s JOIN rooms r ON r.id = s.room_id
            WHERE s.id = ?', $fx['showtimeId']);

        $body = $this->ok($this->get(self::PATH, ['cinema_id' => (string) $room['cinema_id'], 'date' => self::DAY]));

        $this->assertSame((int) $room['cinema_id'], $body['cinema_id']);
        $this->assertSame(self::DAY, $body['date']);
        $this->assertContains(['id' => (int) $room['id'], 'code' => $room['code'], 'name' => $room['name']], $body['rooms']);
        $this->assertSame([$fx['showtimeId'], $overlap, $afterMidnight], array_column($body['items'], 'id'),
            'Lấy tới trước 02:00 giờ rạp hôm sau.');
        $this->assertSame(['id', 'movie_id', 'movie_title_snapshot', 'room_id', 'cinema_name', 'room_code', 'starts_at',
            'ends_at', 'occupied_until', 'sales_open_at', 'sales_close_at', 'format', 'language', 'status', 'updated_at'],
            array_keys($body['items'][0]));
        $this->assertSame('draft', $body['items'][1]['status'], 'Suất nháp vẫn hiện trên lịch.');
    }

    public function testDayIncludesShowtimeSpillingFromPreviousDay(): void
    {
        $fx = $this->attempt();
        // 23:00 ngày 08 giờ rạp, chiếm phòng tới 01:30 ngày 09.
        $this->startsAt($fx['showtimeId'], '2021-03-08 16:00:00');
        $cinema = (int) $this->one('SELECT r.cinema_id AS id FROM showtimes s JOIN rooms r ON r.id = s.room_id
            WHERE s.id = ?', $fx['showtimeId'])['id'];

        $items = $this->ok($this->get(self::PATH, ['cinema_id' => (string) $cinema, 'date' => self::DAY]))['items'];

        $this->assertSame([$fx['showtimeId']], array_column($items, 'id'));
        $this->startsAt($fx['showtimeId'], '2021-03-08 14:30:00');
        $this->assertSame([], $this->ok($this->get(self::PATH, ['cinema_id' => (string) $cinema, 'date' => self::DAY]))['items'],
            'Suất trả phòng đúng 00:00 không lấn sang ngày sau.');
    }

    public function testDefaultsToFirstCinemaAndToday(): void
    {
        $this->attempt();
        $first = $this->one('SELECT id, timezone FROM cinemas WHERE id >= ? ORDER BY id LIMIT 1', 0);

        $body = $this->ok($this->get(self::PATH));

        $this->assertSame((int) $first['id'], $body['cinema_id']);
        $this->assertSame((new \DateTimeImmutable('now', new \DateTimeZone($first['timezone'])))->format('Y-m-d'),
            $body['date']);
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
            'ngày chữ' => [['date' => 'today'], 400, 'invalid_request'],
            'rạp 0' => [['cinema_id' => '0'], 400, 'invalid_request'],
            'rạp lạ' => [['cinema_id' => '999999999'], 404, 'cinema_not_found'],
        ];
    }

    public function testDayRequiresCatalogPermission(): void
    {
        foreach (['customer', 'staff'] as $role) {
            $this->assertSame(403, $this->get(self::PATH, [], $this->account($role))->getStatus(), $role);
        }
        $guest = $this->guest(self::PATH);
        $this->assertSame(401, $guest->getStatus());
        $this->assertSame('no-store', $guest->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('no-store', $this->get(self::PATH, [], $this->account('staff'))->getHeaders()['Cache-Control'] ?? null);
    }

    /** Dời suất sang mốc UTC khác, giữ khoảng cách: chiếu 120 phút, dọn tới phút 150. */
    private function startsAt(int $showtimeId, string $utc): void
    {
        $this->pdo->prepare('UPDATE showtimes SET sales_open_at = DATE_SUB(?, INTERVAL 1 DAY), sales_close_at = ?,
                starts_at = ?, ends_at = DATE_ADD(?, INTERVAL 2 HOUR), occupied_until = DATE_ADD(?, INTERVAL 150 MINUTE)
            WHERE id = ?')->execute([$utc, $utc, $utc, $utc, $utc, $showtimeId]);
    }

    /** Suất nháp cùng phòng và phim, bắt đầu ở `$utc`. */
    private function copyShowtime(int $showtimeId, string $utc): int
    {
        $this->pdo->prepare("INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until, sales_open_at,
                sales_close_at, movie_title_snapshot, duration_minutes_snapshot, cleanup_minutes, layout_version, format,
                language, status, created_at, updated_at)
            SELECT movie_id, room_id, ?, DATE_ADD(?, INTERVAL 2 HOUR), DATE_ADD(?, INTERVAL 150 MINUTE), NULL, NULL,
                movie_title_snapshot, duration_minutes_snapshot, cleanup_minutes, layout_version, format, language,
                'draft', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM showtimes WHERE id = ?")->execute([$utc, $utc, $utc, $showtimeId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->extraShowtimes[] = $id;

        return $id;
    }
}
