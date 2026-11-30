<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Services\PriceRuleService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Giá vé của quản trị (M7 D14): chỉ liệt kê, tạo, ngừng; không cho hai rule đang bật cùng ưu tiên chồng nhau.
 *
 * @group integration
 */
final class AdminPriceRuleTest extends TestCase
{
    use AdminApiFixtureTrait;
    use BookingFixtureTrait;

    private const PATH = '/api/admin/price-rules';
    private const DEACTIVATE = '/api/admin/price-rules/deactivate';

    /** Rule gốc: tháng 1/2027, thứ Hai–Sáu, 18:00–22:00, ưu tiên 1. */
    private const BASE = [
        'valid_from' => '2027-01-01T00:00', 'valid_until' => '2027-02-01T00:00', 'weekday_mask' => '31',
        'local_start_time' => '18:00', 'local_end_time' => '22:00', 'priority' => '1',
    ];

    /** @var list<int> */
    private array $cinemaIds = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo->inTransaction()) {
            foreach ($this->cinemaIds as $id) {
                $this->pdo->prepare('DELETE FROM price_rules WHERE cinema_id = ?')->execute([$id]);
            }
        }
        $this->tearDownHoldFixture('AdminPriceRuleTest');
    }

    public function testCreateStoresCinemaTimesAsUtc(): void
    {
        $fx = $this->place();

        $body = $this->ok($this->post(self::PATH, $this->form($fx, self::BASE + ['price_vnd' => '120000'])), 201);

        $this->assertSame('created', $body['outcome']);
        $row = $this->ruleRow($body['rule_id']);
        $this->assertSame(
            [$fx['cinema'], $fx['seatType'], '2D', '2026-12-31 17:00:00.000000', '2027-01-31 17:00:00.000000', 31,
                '18:00:00', '22:00:00', 120000, 1, 1],
            [(int) $row['cinema_id'], (int) $row['seat_type_id'], $row['format'], $row['valid_from'],
                $row['valid_until'], (int) $row['weekday_mask'], $row['local_start_time'], $row['local_end_time'],
                (int) $row['price_vnd'], (int) $row['priority'], (int) $row['is_active']]
        );
        $this->assertNotNull($row['created_at']);
    }

    public function testEmptyOptionalFieldsMeanNoLimit(): void
    {
        $fx = $this->place();

        $body = $this->ok($this->post(self::PATH, $this->form($fx, [
            'valid_from' => '', 'valid_until' => '', 'weekday_mask' => '', 'local_start_time' => '',
            'local_end_time' => '',
        ])), 201);

        $row = $this->ruleRow($body['rule_id']);
        $this->assertSame([null, null, null, null, null], [$row['valid_from'], $row['valid_until'],
            $row['weekday_mask'], $row['local_start_time'], $row['local_end_time']]);
    }

    public function testCreatedRuleResolvableByPriceRuleService(): void
    {
        $fx = $this->place();
        $this->ok($this->post(self::PATH, $this->form($fx, self::BASE + ['price_vnd' => '120000'])), 201);

        // Thứ Hai 04/01/2027 19:00 giờ rạp.
        $price = (new PriceRuleService(LaravelConnection::on($this->pdo)))->resolve($fx['cinema'], $fx['seatType'], '2D',
            new DateTimeImmutable('2027-01-04 19:00:00', new DateTimeZone('Asia/Ho_Chi_Minh')), 'Asia/Ho_Chi_Minh');

        $this->assertSame(120000, $price);
    }

    #[DataProvider('overlaps')]
    public function testOverlapRejectedOnlyWhenEveryDimensionMeets(array $change, bool $accepted): void
    {
        $fx = $this->place();
        $this->ok($this->post(self::PATH, $this->form($fx, self::BASE)), 201);
        if (($change['seat_type_id'] ?? null) === 'other') {
            $change['seat_type_id'] = (string) $this->place()['seatType'];
        }
        if (($change['cinema_id'] ?? null) === 'other') {
            $change['cinema_id'] = (string) $this->place()['cinema'];
        }

        $response = $this->post(self::PATH, $this->form($fx, $change + self::BASE));

        if ($accepted) {
            $this->ok($response, 201);
        } else {
            $this->assertError(409, 'price_rule_overlap', $response);
            $this->assertCount(1, $this->rulesOf($fx['cinema']));
        }
    }

    public static function overlaps(): array
    {
        return [
            'hiệu lực kề sau' => [['valid_from' => '2027-02-01T00:00', 'valid_until' => '2027-03-01T00:00'], true],
            'hiệu lực kề trước' => [['valid_from' => '2026-12-01T00:00', 'valid_until' => '2027-01-01T00:00'], true],
            'hiệu lực chạm một phút' => [['valid_from' => '2027-01-31T23:59', 'valid_until' => '2027-03-01T00:00'], false],
            'hiệu lực không giới hạn' => [['valid_from' => '', 'valid_until' => ''], false],
            'thứ không giao' => [['weekday_mask' => '96'], true],
            'giao một thứ' => [['weekday_mask' => '48'], false],
            'mọi ngày' => [['weekday_mask' => ''], false],
            'giờ kề sau' => [['local_start_time' => '22:00', 'local_end_time' => '23:00'], true],
            'giờ kề trước' => [['local_start_time' => '17:00', 'local_end_time' => '18:00'], true],
            'giờ chạm một phút' => [['local_start_time' => '21:59', 'local_end_time' => '23:00'], false],
            'cả ngày' => [['local_start_time' => '', 'local_end_time' => ''], false],
            'qua đêm không chạm' => [['local_start_time' => '23:00', 'local_end_time' => '18:00'], true],
            'qua đêm chạm đầu tối' => [['local_start_time' => '21:00', 'local_end_time' => '02:00'], false],
            'qua đêm chạm sau nửa đêm' => [['local_start_time' => '23:00', 'local_end_time' => '19:00'], false],
            'ưu tiên khác' => [['priority' => '2'], true],
            'định dạng khác' => [['format' => '3D'], true],
            'định dạng khác hoa thường' => [['format' => '2d'], true],
            'loại ghế khác' => [['seat_type_id' => 'other'], true],
            'rạp khác' => [['cinema_id' => 'other'], true],
        ];
    }

    public function testTwoOvernightWindowsOverlapAfterMidnight(): void
    {
        $fx = $this->place();
        $this->ok($this->post(self::PATH, $this->form($fx,
            ['local_start_time' => '22:00', 'local_end_time' => '02:00'])), 201);

        $this->assertError(409, 'price_rule_overlap', $this->post(self::PATH, $this->form($fx,
            ['local_start_time' => '01:00', 'local_end_time' => '03:00'])));
    }

    public function testDeactivatedRuleDoesNotBlockAndKeepsPublishedPrices(): void
    {
        $fx = $this->place();
        $id = $this->ok($this->post(self::PATH, $this->form($fx)), 201)['rule_id'];
        $seats = fn (): array => $this->pdo->query('SELECT seat_id, price_vnd FROM showtime_seats
            WHERE showtime_id = ' . $fx['showtimeId'] . ' ORDER BY seat_id')->fetchAll();
        $before = $seats();

        $this->assertSame('deactivated', $this->ok($this->post(self::DEACTIVATE, ['rule_id' => $id]))['outcome']);
        $this->assertSame('deactivated', $this->ok($this->post(self::DEACTIVATE, ['rule_id' => $id]))['outcome']);

        $this->assertSame(0, (int) $this->ruleRow($id)['is_active']);
        $this->assertSame($before, $seats(), 'Giá đã publish không đổi.');
        $this->ok($this->post(self::PATH, $this->form($fx)), 201);
        $this->assertError(404, 'price_rule_not_found', $this->post(self::DEACTIVATE, ['rule_id' => 999999999]));
    }

    #[DataProvider('invalid')]
    public function testInvalidRuleRejected(array $change, int $status, string $error): void
    {
        $fx = $this->place();

        $this->assertError($status, $error, $this->post(self::PATH, $this->form($fx, $change)));
        $this->assertSame([], $this->rulesOf($fx['cinema']));
    }

    public static function invalid(): array
    {
        return [
            'giá dưới sàn' => [['price_vnd' => '999'], 400, 'invalid_price'],
            'giá trên trần' => [['price_vnd' => '10000001'], 400, 'invalid_price'],
            'giá chữ' => [['price_vnd' => '90.000'], 400, 'invalid_request'],
            'giá quá dài' => [['price_vnd' => str_repeat('9', 30)], 400, 'invalid_request'],
            'hiệu lực ngược' => [['valid_from' => '2027-02-01T00:00', 'valid_until' => '2027-01-01T00:00'], 400, 'invalid_validity'],
            'hiệu lực rỗng' => [['valid_from' => '2027-02-01T00:00', 'valid_until' => '2027-02-01T00:00'], 400, 'invalid_validity'],
            'ngày không có' => [['valid_from' => '2027-02-30T00:00'], 400, 'invalid_validity'],
            'giờ hiệu lực có giây' => [['valid_from' => '2027-02-01T00:00:00'], 400, 'invalid_validity'],
            'năm ngoài miền' => [['valid_until' => '9999-12-31T23:59'], 400, 'invalid_validity'],
            'một đầu giờ' => [['local_start_time' => '18:00'], 400, 'invalid_time_window'],
            'hai đầu bằng nhau' => [['local_start_time' => '18:00', 'local_end_time' => '18:00'], 400, 'invalid_time_window'],
            'giờ 24' => [['local_start_time' => '24:00', 'local_end_time' => '02:00'], 400, 'invalid_time_window'],
            'không ngày nào' => [['weekday_mask' => '0'], 400, 'invalid_weekdays'],
            'mask ngoài miền' => [['weekday_mask' => '128'], 400, 'invalid_weekdays'],
            'ưu tiên quá lớn' => [['priority' => '1001'], 400, 'invalid_priority'],
            'ưu tiên âm' => [['priority' => '-1'], 400, 'invalid_request'],
            'định dạng rỗng' => [['format' => ''], 400, 'invalid_format'],
            'định dạng thừa cách' => [['format' => ' 2D'], 400, 'invalid_format'],
            'định dạng quá dài' => [['format' => str_repeat('x', 21)], 400, 'invalid_format'],
            'định dạng có xuống dòng' => [['format' => "2\nD"], 400, 'invalid_format'],
            'rạp lạ' => [['cinema_id' => '999999999'], 404, 'cinema_not_found'],
            'loại ghế lạ' => [['seat_type_id' => '999999999'], 404, 'seat_type_not_found'],
            'giá là mảng' => [['price_vnd' => ['1']], 400, 'invalid_request'],
        ];
    }

    public function testInactiveSeatTypeRejected(): void
    {
        $fx = $this->place();
        $this->pdo->prepare('UPDATE seat_types SET is_active = 0 WHERE id = ?')->execute([$fx['seatType']]);

        $this->assertError(404, 'seat_type_not_found', $this->post(self::PATH, $this->form($fx)));
    }

    public function testListShowsRulesActiveFirstWithOptions(): void
    {
        $fx = $this->place();
        $old = $this->ok($this->post(self::PATH, $this->form($fx, ['priority' => '1'])), 201)['rule_id'];
        $new = $this->ok($this->post(self::PATH, $this->form($fx, ['priority' => '2'])), 201)['rule_id'];
        $this->ok($this->post(self::DEACTIVATE, ['rule_id' => $new]));

        $body = $this->ok($this->get(self::PATH, ['cinema_id' => (string) $fx['cinema']]));

        $this->assertSame($fx['cinema'], $body['cinema_id']);
        $this->assertSame([$old, $new], array_column($body['items'], 'id'));
        $this->assertSame([true, false], array_column($body['items'], 'is_active'));
        $first = $body['items'][0];
        $this->assertSame(['id' => $fx['seatType'], 'name' => 'Ghế hold test'], $first['seat_type']);
        $this->assertSame([90000, 1, null, null, null, null, null, '2D'], [$first['price_vnd'], $first['priority'],
            $first['valid_from'], $first['valid_until'], $first['weekday_mask'], $first['local_start_time'],
            $first['local_end_time'], $first['format']]);
        $this->assertContains($fx['cinema'], array_column($body['cinemas'], 'id'));
        $this->assertContains($fx['seatType'], array_column($body['seat_types'], 'id'));
        $this->assertContains('2D', $body['formats']);
        $paged = $this->ok($this->get(self::PATH, ['cinema_id' => (string) $fx['cinema'], 'per_page' => '1']));
        $this->assertSame([[$old], true], [array_column($paged['items'], 'id'), $paged['pagination']['has_more']]);
        $this->assertError(404, 'cinema_not_found', $this->get(self::PATH, ['cinema_id' => '999999999']));
        $this->assertError(400, 'invalid_request', $this->get(self::PATH, ['cinema_id' => 'x']));
    }

    public function testListShowsUtcValidityAndClockTimes(): void
    {
        $fx = $this->place();
        $this->ok($this->post(self::PATH, $this->form($fx, self::BASE)), 201);

        [$row] = $this->ok($this->get(self::PATH, ['cinema_id' => (string) $fx['cinema']]))['items'];

        $this->assertSame(['2026-12-31T17:00:00.000000Z', '2027-01-31T17:00:00.000000Z', 31, '18:00', '22:00'], [
            $row['valid_from'], $row['valid_until'], $row['weekday_mask'], $row['local_start_time'],
            $row['local_end_time'],
        ]);
    }

    public function testOnlyAdminWithCsrfCanWrite(): void
    {
        $fx = $this->place();
        $staff = $this->account('staff');

        $this->assertSame(403, $this->post(self::PATH, $this->form($fx), $staff)->getStatus());
        $this->assertSame(403, $this->get(self::PATH, [], $staff)->getStatus());
        $this->assertSame(403, $this->post(self::PATH, $this->form($fx), null, null)->getStatus());
        $this->assertSame(403, $this->post(self::DEACTIVATE, ['rule_id' => 1], null, 'sai')->getStatus());
        $this->assertSame(401, $this->guest(self::PATH)->getStatus());
        $this->assertSame([], $this->rulesOf($fx['cinema']));
    }

    public function testPageShellForAdminOnly(): void
    {
        $this->assertSame(403, $this->get('/admin/price-rules', [], $this->account('staff'))->getStatus());

        $response = $this->get('/admin/price-rules');

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $root = $xpath->query('//*[@id="admin-price-rules"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('/api/admin/price-rules', $root->getAttribute('data-api'));
        $this->assertNotSame('', $root->getAttribute('data-csrf-token'));
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-price-rules.js"]')->length);
    }

    public function testConcurrentOverlappingCreateOnlyOne(): void
    {
        $fx = $this->place();

        $outcomes = $this->race($fx['cinema'], $fx['seatType']);

        sort($outcomes);
        $this->assertSame(['created', 'price_rule_overlap'], $outcomes);
        $this->assertCount(1, $this->rulesOf($fx['cinema']));
    }

    /** @return array{cinema:int,seatType:int,showtimeId:int} */
    private function place(): array
    {
        $fx = $this->makeFixture();
        $statement = $this->pdo->prepare('SELECT r.cinema_id, s.seat_type_id FROM rooms r JOIN seats s ON s.room_id = r.id
            WHERE r.id = ? LIMIT 1');
        $statement->execute([$fx['roomId']]);
        $row = $statement->fetch();
        $this->cinemaIds[] = (int) $row['cinema_id'];

        return ['cinema' => (int) $row['cinema_id'], 'seatType' => (int) $row['seat_type_id'],
            'showtimeId' => $fx['showtimeId']];
    }

    /** @param array<string,mixed> $change */
    private function form(array $fx, array $change = []): array
    {
        return $change + [
            'cinema_id' => (string) $fx['cinema'], 'seat_type_id' => (string) $fx['seatType'], 'format' => '2D',
            'price_vnd' => '90000', 'priority' => '0', 'valid_from' => '', 'valid_until' => '', 'weekday_mask' => '',
            'local_start_time' => '', 'local_end_time' => '',
        ];
    }

    /** @return array<string,mixed> */
    private function ruleRow(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM price_rules WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        $this->assertIsArray($row);

        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function rulesOf(int $cinemaId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM price_rules WHERE cinema_id = ? ORDER BY id');
        $statement->execute([$cinemaId]);

        return $statement->fetchAll();
    }

    /**
     * Test giữ khóa dòng rạp cho tới khi cả hai process cùng chờ ở đó, nên chắc chắn chúng chạy chồng nhau.
     *
     * @return list<string>
     */
    private function race(int $cinemaId, int $seatTypeId): array
    {
        $dir = sys_get_temp_dir() . '/pricerace-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $barrier = $dir . '/barrier';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4', getenv('CINEMA_DB_HOST'),
            getenv('CINEMA_DB_PORT'));
        $workers = [];
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM cinemas WHERE id = ? FOR UPDATE')->execute([$cinemaId]);
            foreach ([0, 1] as $i) {
                $ready = "{$dir}/ready{$i}";
                $result = "{$dir}/result{$i}";
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, dirname(__DIR__, 2) . '/Support/price_rule_worker.php', $dsn,
                        (string) getenv('CINEMA_DB_USER'), (string) $cinemaId, (string) $seatTypeId, $barrier, $ready,
                        $result],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    null,
                    [
                        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                        'CINEMA_DB_PASSWORD' => (string) getenv('CINEMA_DB_PASSWORD'),
                    ]
                );
                $this->assertIsResource($proc);
                $workers[] = compact('proc', 'pipes', 'ready', 'result');
            }
            $ids = [];
            $this->waitUntil(function () use ($workers, &$ids): bool {
                $ids = [];
                foreach ($workers as $worker) {
                    $ready = is_file($worker['ready'])
                        ? json_decode((string) file_get_contents($worker['ready']), true) : null;
                    if (is_array($ready)) {
                        $ids[] = (int) $ready['connection_id'];
                    }
                }

                return count($ids) === count($workers);
            }, 'Worker không báo sẵn sàng.');
            file_put_contents($barrier, 'go');
            $waiting = $this->pdo->prepare(
                'SELECT COUNT(DISTINCT t.PROCESSLIST_ID) FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                 WHERE l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = \'cinemas\'
                   AND t.PROCESSLIST_ID IN (?, ?)'
            );
            $this->waitUntil(function () use ($waiting, $ids): bool {
                $waiting->execute($ids);

                return (int) $waiting->fetchColumn() === 2;
            }, 'Chưa thấy đủ worker chờ khóa rạp.');
            $this->pdo->commit();

            return array_map(function (array $worker): string {
                $this->waitUntil(static fn (): bool => !proc_get_status($worker['proc'])['running'], 'Worker timeout.');
                $outcome = json_decode((string) @file_get_contents($worker['result']), true);
                $this->assertIsArray($outcome);

                return (string) $outcome['outcome'];
            }, $workers);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach ($workers as $worker) {
                if (proc_get_status($worker['proc'])['running']) {
                    proc_terminate($worker['proc'], 9);
                }
                foreach ($worker['pipes'] as $pipe) {
                    fclose($pipe);
                }
                proc_close($worker['proc']);
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    private function waitUntil(callable $done, string $message): void
    {
        $deadline = microtime(true) + 30.0;
        while (!$done()) {
            if (microtime(true) > $deadline) {
                $this->fail($message);
            }
            usleep(5000);
        }
    }
}
