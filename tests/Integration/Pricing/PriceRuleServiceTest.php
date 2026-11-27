<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing;

use App\Services\PriceRuleService;
use App\Services\Pricing\IndeterminatePriceException;
use App\Tests\Support\LaravelConnection;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * PriceRuleService trên MySQL THẬT — phần SQLite không thể chứng minh:
 * - Collation `utf8mb4_0900_ai_ci` KHÔNG phân biệt hoa/thường, nên `format`
 *   bị đẩy ra khỏi SQL và so trong PHP (`===`). Test này chứng minh điều đó.
 * - Kiểu cột thật: `TIME`, `DATETIME(6)`, `SMALLINT UNSIGNED`, `BIGINT`.
 * - `price_vnd BIGINT` + `CHECK (price_vnd >= 0)`: giá âm bị DB chặn, giá 0 hợp lệ.
 *
 * Chạy trên DB integration chuẩn `cinema_booking_test` (host/credential từ env),
 * đúng convention của `MovieModelTest`/`Wave2Test`/`Wave3Test`/`Wave4Test`.
 * Guard tên DB TRƯỚC mọi DML — không bao giờ chạm `cinema_booking` (dev).
 *
 * Fixture do chính test tạo trong transaction của CALLER, ROLLBACK ở tearDown;
 * không phụ thuộc seed.
 */
final class PriceRuleServiceTest extends TestCase
{
    private const CINEMA = 7;
    private const SEAT_TYPE = 3;
    private const FORMAT = '2D';
    private const TZ = 'Asia/Ho_Chi_Minh';

    /** DB integration chuẩn của repo (giống MovieModelTest/Wave2-4Test). */
    private const TEST_DB = 'cinema_booking_test';

    private PDO $pdo;
    private PriceRuleService $service;

    protected function setUp(): void
    {
        // Host/credential đọc từ env; chỉ TÊN DB cố định theo convention repo.
        $config = require __DIR__ . '/../../../config/cinema/database.php';
        $config['name'] = self::TEST_DB;

        // PDO đếm query đi qua CHÍNH connection của test ⇒ service dùng đúng
        // connection này (giữ được tính chất "caller transaction" của test).
        $this->pdo = new PriceRuleQueryCountingPdo(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) $config['host'],
                (int) $config['port'],
                self::TEST_DB
            ),
            (string) $config['user'],
            (string) $config['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );

        // Fail-loud nếu chạy nhầm DB — KHÔNG fallback, KHÔNG skip.
        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame(
            self::TEST_DB,
            $actual,
            "Phải chạy trên " . self::TEST_DB . ", đang chạy trên '{$actual}'"
        );

        $this->service = new PriceRuleService(LaravelConnection::on($this->pdo));

        $this->pdo->beginTransaction();
        try {
            $this->seedParents();
        } catch (\Throwable $e) {
            // setUp lỗi thì PHPUnit KHÔNG gọi tearDown → tự rollback.
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * FK bắt buộc: rule chỉ tồn tại được khi cinema + seat_type đã có.
     * Gọi MỘT LẦN cho mỗi test (nhiều rule chung bộ cha đã có sẵn).
     *
     * Tạo thêm 2 loại ghế (id +1, +2) cho các ca batch nhiều loại ghế.
     */
    private function seedParents(): void
    {
        $this->pdo->prepare(
            'INSERT INTO cinemas (id, code, name, address, timezone) VALUES (?, ?, ?, ?, ?)'
        )->execute([self::CINEMA, 'pricetest-c', 'Price Test', 'addr', self::TZ]);

        $this->pdo->prepare(
            'INSERT INTO seat_types (id, code, name) VALUES (?, ?, ?)'
        )->execute([self::SEAT_TYPE, 'pricetest-st', 'Price Test Type']);

        foreach ([1, 2] as $offset) {
            $this->pdo->prepare(
                'INSERT INTO seat_types (id, code, name) VALUES (?, ?, ?)'
            )->execute([
                self::SEAT_TYPE + $offset,
                'pricetest-st-' . $offset,
                'Price Test Type ' . $offset,
            ]);
        }
    }

    private function rule(array $overrides = []): void
    {
        $row = array_merge([
            'cinema_id' => self::CINEMA,
            'seat_type_id' => self::SEAT_TYPE,
            'format' => self::FORMAT,
            'valid_from' => null,
            'valid_until' => null,
            'weekday_mask' => null,
            'local_start_time' => null,
            'local_end_time' => null,
            'price_vnd' => 75000,
            'priority' => 0,
            'is_active' => 1,
        ], $overrides);

        $cols = array_keys($row);
        $sql = 'INSERT INTO price_rules (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $this->pdo->prepare($sql)->execute(array_values($row));
    }

    private function local(string $when): DateTimeImmutable
    {
        return new DateTimeImmutable($when, new DateTimeZone(self::TZ));
    }

    private function resolve(DateTimeImmutable $startsAt): int
    {
        return $this->service->resolve(self::CINEMA, self::SEAT_TYPE, self::FORMAT, $startsAt, self::TZ);
    }

    public function testFormatIsCaseSensitiveDespiteCiCollation(): void
    {
        $this->rule(['format' => '2D', 'price_vnd' => 75000]);
        $this->rule(['format' => '2d', 'price_vnd' => 11111]);

        // Nếu đẩy `format` vào SQL, collation ai_ci sẽ cho cả 2 dòng khớp
        // '2D' và sinh TIE. Hợp đồng yêu cầu so chính xác trong PHP.
        $this->assertSame(75000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testFormatWithSurroundingSpacesIsNotNormalised(): void
    {
        $this->rule(['format' => ' 2D', 'price_vnd' => 22222]);

        $this->assertSame(22222, $this->service->resolve(
            self::CINEMA,
            self::SEAT_TYPE,
            ' 2D',
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        ));

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail("'2D' không được khớp rule ' 2D'");
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }
    }

    public function testMicrosecondPrecisionOnUtcBoundaries(): void
    {
        $this->rule([
            'valid_from' => '2026-06-01 03:00:00.000000',
            'valid_until' => '2026-06-01 04:00:00.000000',
            'price_vnd' => 90000,
        ]);

        $this->assertSame(90000, $this->resolve($this->local('2026-06-01 10:00:00.000000')));
        $this->assertSame(90000, $this->resolve($this->local('2026-06-01 10:59:59.999999')));

        $atClose = $this->local('2026-06-01 11:00:00.000000');
        try {
            $this->resolve($atClose);
            $this->fail('Cận đóng là nửa mở');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }
    }

    public function testRealTimeColumnAndOvernightWindow(): void
    {
        $this->rule([
            'weekday_mask' => 0b1000000, // Chủ Nhật
            'local_start_time' => '22:00:00',
            'local_end_time' => '02:00:00',
            'price_vnd' => 77777,
        ]);

        // Cột TIME thật trả về chuỗi 'HH:MM:SS'.
        $ruleId = (int) $this->pdo->lastInsertId();
        $raw = $this->pdo->query('SELECT local_start_time FROM price_rules WHERE id = ' . $ruleId)->fetchColumn();
        $this->assertSame('22:00:00', $raw);

        $this->assertSame(77777, $this->resolve($this->local('2026-06-07 23:00:00')));  // CN
        $this->assertThrowsMissing(fn (): int => $this->resolve($this->local('2026-06-08 01:00:00'))); // T2
    }

    public function testNonClockTimeColumnValueIsBrokenConfiguration(): void
    {
        // MySQL TIME chấp nhận 838:59:59 (ngoài 24h) — service phải coi là hỏng.
        $this->rule([
            'local_start_time' => '838:59:59',
            'local_end_time' => '01:00:00',
        ]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('TIME ngoài 24h phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testZeroPriceIsValidAndNegativePriceIsRejectedByCheckConstraint(): void
    {
        $this->rule(['price_vnd' => 0]);
        $this->assertSame(0, $this->resolve($this->local('2026-06-01 10:00:00')));

        // CHECK (price_vnd >= 0) của schema thật chặn giá âm ở tầng DB.
        $this->expectException(PDOException::class);
        $this->rule(['price_vnd' => -1]);
    }

    public function testPriceVndReturnsPhpIntFromBigintColumn(): void
    {
        $this->rule(['price_vnd' => 4294967296]); // 2^32, vượt INT 32-bit
        $price = $this->resolve($this->local('2026-06-01 10:00:00'));

        $this->assertIsInt($price);
        $this->assertSame(4294967296, $price);
    }

    /**
     * Cột thật KHÔNG có CHECK cho weekday_mask (schema chỉ có CHECK price >= 0).
     * Vì vậy 255 vẫn INSERT được ở tầng DB, và service phải tự phòng vệ coi là
     * cấu hình hỏng — đây là lý do hợp đồng yêu cầu kiểm cấu hình candidate.
     */
    public function testWeekdayMaskOutOfContractRangeIsStoredButTreatedAsBroken(): void
    {
        $this->rule(['weekday_mask' => 255]);
        $ruleId = (int) $this->pdo->lastInsertId();

        // Đọc theo đúng id vừa tạo — `LIMIT 1` không có ORDER BY là không tất định.
        $stored = $this->pdo->query('SELECT weekday_mask FROM price_rules WHERE id = ' . $ruleId)->fetchColumn();
        $this->assertSame(255, (int) $stored, 'DB không chặn giá trị ngoài miền hợp đồng');

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('mask ngoài 0..127 phải bị coi là cấu hình hỏng');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testIsActiveColumnFiltersInactiveRules(): void
    {
        $this->rule(['price_vnd' => 75000, 'is_active' => 0]);
        $this->rule(['price_vnd' => 45000, 'is_active' => 1]);

        $this->assertSame(45000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testPriorityTieOnRealRowsIsIndeterminate(): void
    {
        $this->rule(['price_vnd' => 75000, 'priority' => 5]);
        $this->rule(['price_vnd' => 90000, 'priority' => 5]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Đồng hạng ở đỉnh phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::TIE, $e->reason());
            $this->assertCount(2, $e->context()['rule_ids']);
        }
    }

    public function testNoMatchingRuleOnRealRowsIsMissing(): void
    {
        $this->rule(['weekday_mask' => 0]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('mask = 0 phải không khớp ngày nào');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }
    }

    public function testReversedValidityBoundsAreStoredByMysqlButTreatedAsBroken(): void
    {
        // Schema KHÔNG có CHECK cho thứ tự cận → MySQL vẫn INSERT được.
        $this->rule([
            'valid_from' => '2026-06-01 04:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);
        $ruleId = (int) $this->pdo->lastInsertId();

        $stored = $this->pdo->query('SELECT valid_from, valid_until FROM price_rules WHERE id = ' . $ruleId)
            ->fetch(\PDO::FETCH_NUM);
        $this->assertSame('2026-06-01 04:00:00.000000', $stored[0]);
        $this->assertSame('2026-06-01 03:00:00.000000', $stored[1]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Cận đảo chiều phải là BROKEN_RULE trên MySQL thật');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('valid_from', $e->context()['problem']);
        }
    }

    public function testEqualValidityBoundsAreBrokenOnRealDatetime6(): void
    {
        $this->rule([
            'valid_from' => '2026-06-01 03:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
            'price_vnd' => 70000,
        ]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Hai cận bằng nhau phải là khoảng rỗng hỏng');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('khoảng rỗng', $e->context()['problem']);
        }
    }

    public function testMicrosecondDifferenceSurvivesRealDatetime6RoundTrip(): void
    {
        $this->rule([
            'valid_from' => '2026-06-01 03:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000001',
            'price_vnd' => 61616,
        ]);

        // Cột DATETIME(6) phải giữ được 1 microsecond khác biệt.
        $ruleId = (int) $this->pdo->lastInsertId();
        $until = $this->pdo->query('SELECT valid_until FROM price_rules WHERE id = ' . $ruleId)->fetchColumn();
        $this->assertSame('2026-06-01 03:00:00.000001', $until);

        $this->assertSame(61616, $this->resolve($this->local('2026-06-01 10:00:00.000000')));
    }

    /**
     * Service phải chạy TRONG transaction của caller và không tự kết thúc nó:
     * đây là điều publisher tương lai dựa vào để rollback cả `showtime_seats`.
     *
     * Bốn điều kiện: (1) caller begin, (2) rule do caller INSERT chưa commit →
     * resolve nhìn thấy qua CÙNG connection, (3) resolve thành công VÀ resolve
     * ném lỗi đều không kết thúc transaction, (4) caller rollback sạch fixture.
     */
    public function testResolveRunsInsideCallerTransactionAndLeavesItOpen(): void
    {
        $this->assertTrue($this->pdo->inTransaction(), 'Caller phải tự begin');

        $this->rule(['price_vnd' => 51500]);
        $ruleId = (int) $this->pdo->lastInsertId();

        // (2) Rule CHƯA COMMIT vẫn nhìn thấy — chứng minh resolve dùng đúng
        // connection của caller, không phải connection riêng.
        $this->assertSame(51500, $this->resolve($this->local('2026-06-01 10:00:00')));

        // (3a) Resolve thành công → transaction vẫn mở.
        $this->assertTrue($this->pdo->inTransaction(), 'Resolve OK không được commit/commit im lặng');

        // (3b) Resolve ném lỗi → transaction vẫn mở, không bị rollback lặng.
        try {
            $this->service->resolve(
                self::CINEMA,
                self::SEAT_TYPE,
                'KHONG-CO-FORMAT',
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->fail('Format không có rule phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }

        $this->assertTrue(
            $this->pdo->inTransaction(),
            'Resolve ném lỗi không được rollback transaction của caller'
        );

        // (4) Caller tự rollback được đúng fixture của mình.
        $this->pdo->rollBack();
        $this->assertFalse($this->pdo->inTransaction());

        $count = $this->pdo->query('SELECT COUNT(*) FROM price_rules WHERE id = ' . $ruleId)->fetchColumn();
        $this->assertSame(0, (int) $count, 'Rollback của caller phải xoá rule chưa commit');
    }

    public function testBrokenRuleInsideCallerTransactionDoesNotEndIt(): void
    {
        $this->rule([
            'valid_from' => '2026-06-01 04:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Cận đảo chiều phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }

        // Publisher cần transaction còn sống để tự rollback — service không được
        // tự ý kết thúc nó.
        $this->assertTrue($this->pdo->inTransaction());
    }

    private function assertThrowsMissing(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Phải ném IndeterminatePriceException (MISSING)');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }
    }

    // ================= API batch trên MySQL thật =================

    /**
     * Batch phải đọc candidate bằng MỘT SELECT cho mọi loại ghế.
     *
     * Seam ở TẦNG KẾT NỐI (đếm `prepare` trên câu đọc `from `price_rules``),
     * không thêm hook vào production code.
     */
    public function testBatchFetchesCandidatesWithASingleSelect(): void
    {
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 1, 'price_vnd' => 120000]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 2, 'price_vnd' => 0]);

        $this->pdo->priceRuleSelectCount = 0;

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [self::SEAT_TYPE, self::SEAT_TYPE + 1, self::SEAT_TYPE + 2],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame(
            1,
            $this->pdo->priceRuleSelectCount,
            'Batch phải đọc candidate bằng ĐÚNG MỘT SELECT cho mọi loại ghế'
        );
        $this->assertSame([
            self::SEAT_TYPE => 75000,
            self::SEAT_TYPE + 1 => 120000,
            self::SEAT_TYPE + 2 => 0,
        ], $prices);
    }

    /**
     * Batch với MỘT loại ghế phải cho kết quả tương đương `resolve()`.
     */
    public function testBatchSingleSeatTypeMatchesResolveOnRealRows(): void
    {
        $this->rule(['price_vnd' => 75000]);
        $startsAt = $this->local('2026-06-01 10:00:00');

        $batch = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [self::SEAT_TYPE],
            self::FORMAT,
            $startsAt,
            self::TZ
        );
        $single = $this->service->resolve(
            self::CINEMA,
            self::SEAT_TYPE,
            self::FORMAT,
            $startsAt,
            self::TZ
        );

        $this->assertSame([self::SEAT_TYPE => $single], $batch);
        $this->assertSame(75000, $single);
    }

    /**
     * Loại ghế không có candidate ⇒ MISSING, cả batch fail.
     */
    public function testBatchSeatTypeWithoutCandidateIsMissing(): void
    {
        $this->rule(['price_vnd' => 75000]);

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [self::SEAT_TYPE, self::SEAT_TYPE + 99],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->fail('Loại ghế thiếu candidate phải ném MISSING');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
            $this->assertSame(self::SEAT_TYPE + 99, $e->context()['seat_type_id']);
        }
    }

    /**
     * TIE ở một loại ghế ⇒ cả batch fail (không trả kết quả một phần).
     */
    public function testBatchTieInOneSeatTypeFailsWholeCall(): void
    {
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'price_vnd' => 75000, 'priority' => 5]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'price_vnd' => 90000, 'priority' => 5]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 1, 'price_vnd' => 120000]);

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [self::SEAT_TYPE, self::SEAT_TYPE + 1],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->fail('TIE ở một loại ghế phải làm hỏng cả batch');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::TIE, $e->reason());
            $this->assertSame(self::SEAT_TYPE, $e->context()['seat_type_id']);
        }
    }

    /**
     * Rule hỏng của một loại ghế KHÔNG nhiễu nhóm đang resolve.
     */
    public function testBatchRuleOfOtherSeatTypeDoesNotDisturbResolvingGroup(): void
    {
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'price_vnd' => 75000]);
        // Rule hỏng cấu hình (weekday_mask ngoài 0..127) của loại ghế KHÁC.
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 1, 'weekday_mask' => 255]);

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [self::SEAT_TYPE],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame([self::SEAT_TYPE => 75000], $prices);
    }

    /**
     * Rule hỏng NGOÀI khoảng thời gian vẫn phải báo lỗi đúng hợp đồng.
     *
     * Cấu hình được kiểm TRƯỚC khi xét khớp thời gian ⇒ rule hỏng không được
     * lọc mất ở tầng SQL.
     */
    public function testBatchBrokenRuleOutsideTimeWindowStillFails(): void
    {
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'price_vnd' => 75000]);
        $this->rule([
            'seat_type_id' => self::SEAT_TYPE + 1,
            'valid_from' => '2026-06-01 04:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [self::SEAT_TYPE, self::SEAT_TYPE + 1],
                self::FORMAT,
                $this->local('2026-07-01 10:00:00'),
                self::TZ
            );
            $this->fail('Rule hỏng ngoài khoảng thời gian vẫn phải báo lỗi');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertSame(self::SEAT_TYPE + 1, $e->context()['seat_type_id']);
        }
    }

    /**
     * Format so khớp CHÍNH XÁC trên collation `utf8mb4_0900_ai_ci` của MySQL thật.
     */
    public function testBatchKeepsExactFormatMatchOnRealCollation(): void
    {
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'format' => '2D', 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'format' => '2d', 'price_vnd' => 11111]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 1, 'format' => '2D', 'price_vnd' => 120000]);

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [self::SEAT_TYPE, self::SEAT_TYPE + 1],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame([
            self::SEAT_TYPE => 75000,
            self::SEAT_TYPE + 1 => 120000,
        ], $prices);
    }

    /**
     * Biên thời gian nửa mở `[from, until)` giữ nguyên ở đường batch.
     */
    public function testBatchKeepsHalfOpenTimeBoundaryOnRealDatetime6(): void
    {
        $this->rule([
            'valid_from' => '2026-06-01 03:00:00.000000',
            'valid_until' => '2026-06-01 04:00:00.000000',
            'price_vnd' => 90000,
        ]);

        $atOpen = $this->local('2026-06-01 10:00:00.000000');
        $atClose = $this->local('2026-06-01 11:00:00.000000');

        $this->assertSame(
            [self::SEAT_TYPE => 90000],
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [self::SEAT_TYPE],
                self::FORMAT,
                $atOpen,
                self::TZ
            )
        );

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [self::SEAT_TYPE],
                self::FORMAT,
                $atClose,
                self::TZ
            );
            $this->fail('Cận đóng là nửa mở');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }
    }

    /**
     * ID trùng bị loại, ID không hợp lệ bị từ chối, danh sách rỗng trả map rỗng
     * mà KHÔNG query.
     */
    public function testBatchDeduplicatesSortsAndRejectsInvalidIds(): void
    {
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 1, 'price_vnd' => 120000]);

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [self::SEAT_TYPE + 1, self::SEAT_TYPE, self::SEAT_TYPE + 1],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );
        $this->assertSame([
            self::SEAT_TYPE => 75000,
            self::SEAT_TYPE + 1 => 120000,
        ], $prices);

        foreach ([0, -1] as $invalid) {
            try {
                $this->service->resolveForSeatTypes(
                    self::CINEMA,
                    [$invalid],
                    self::FORMAT,
                    $this->local('2026-06-01 10:00:00'),
                    self::TZ
                );
                $this->fail('seatTypeId không hợp lệ phải bị từ chối');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('seatTypeId', $e->getMessage());
            }
        }

        // Danh sách rỗng ⇒ map rỗng, KHÔNG query.
        $this->pdo->priceRuleSelectCount = 0;
        $this->assertSame(
            [],
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            )
        );
        $this->assertSame(0, $this->pdo->priceRuleSelectCount, 'Danh sách rỗng không được query');
    }

    /**
     * Batch KHÔNG sở hữu transaction của caller: thành công lẫn ném lỗi đều
     * không commit/rollback transaction đó.
     */
    public function testBatchDoesNotOwnCallerTransaction(): void
    {
        $this->assertTrue($this->pdo->inTransaction(), 'Caller phải tự begin');

        $this->rule(['price_vnd' => 75000]);

        $this->service->resolveForSeatTypes(
            self::CINEMA,
            [self::SEAT_TYPE],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );
        $this->assertTrue($this->pdo->inTransaction(), 'Batch OK không được commit im lặng');

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [self::SEAT_TYPE + 99],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->fail('Loại ghế không có candidate phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }

        $this->assertTrue(
            $this->pdo->inTransaction(),
            'Batch ném lỗi không được rollback transaction của caller'
        );
    }

    /**
     * Hợp đồng chọn lỗi xác định trên dữ liệu thật: nhiều loại ghế cùng lỗi
     * ⇒ exception LUÔN thuộc loại ghế ID nhỏ nhất, bất kể thứ tự input.
     *
     * Fixture dùng ID tăng dần thật (SEAT_TYPE, +1, +2):
     *   SEAT_TYPE     — BROKEN_RULE (weekday_mask=255 ngoài miền 0..127)
     *   SEAT_TYPE + 1 — MISSING (không có candidate)
     *   SEAT_TYPE + 2 — TIE (hai rule cùng priority)
     */
    public function testBatchReportsSmallestFailingSeatTypeIdRegardlessOfInputOrder(): void
    {
        $this->rule(['seat_type_id' => self::SEAT_TYPE, 'weekday_mask' => 255]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 2, 'price_vnd' => 120000, 'priority' => 5]);
        $this->rule(['seat_type_id' => self::SEAT_TYPE + 2, 'price_vnd' => 130000, 'priority' => 5]);

        $startsAt = $this->local('2026-06-01 10:00:00');

        $report = function (array $order) use ($startsAt): IndeterminatePriceException {
            try {
                $this->service->resolveForSeatTypes(
                    self::CINEMA,
                    $order,
                    self::FORMAT,
                    $startsAt,
                    self::TZ
                );
                $this->fail('Batch có nhiều loại ghế lỗi phải ném exception');
            } catch (IndeterminatePriceException $e) {
                return $e;
            }
        };

        foreach ([
            [self::SEAT_TYPE, self::SEAT_TYPE + 1, self::SEAT_TYPE + 2],
            [self::SEAT_TYPE + 2, self::SEAT_TYPE + 1, self::SEAT_TYPE],
            [self::SEAT_TYPE + 2, self::SEAT_TYPE, self::SEAT_TYPE + 1],
            [self::SEAT_TYPE + 1, self::SEAT_TYPE + 2, self::SEAT_TYPE],
        ] as $order) {
            $e = $report($order);
            $this->assertSame(
                self::SEAT_TYPE,
                $e->context()['seat_type_id'],
                'Lỗi phải thuộc seat type nhỏ nhất, input [' . implode(', ', $order) . ']'
            );
            $this->assertSame(
                IndeterminatePriceException::BROKEN_RULE,
                $e->reason(),
                'Reason phải theo seat type nhỏ nhất, input [' . implode(', ', $order) . ']'
            );
        }

        // Bỏ seat type nhỏ nhất ⇒ lỗi chuyển sang loại ghế nhỏ nhất còn lại.
        $e = $report([self::SEAT_TYPE + 2, self::SEAT_TYPE + 1]);
        $this->assertSame(self::SEAT_TYPE + 1, $e->context()['seat_type_id']);
        $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());

        $e = $report([self::SEAT_TYPE + 2]);
        $this->assertSame(self::SEAT_TYPE + 2, $e->context()['seat_type_id']);
        $this->assertSame(IndeterminatePriceException::TIE, $e->reason());
    }
}

/**
 * PDO đếm số lần SELECT trên `price_rules` — seam test cho bằng chứng "batch
 * chỉ fetch candidate một lần". Seam ở TẦNG KẾT NỐI (đếm `prepare`),
 * không thêm hook vào production code.
 */
final class PriceRuleQueryCountingPdo extends PDO
{
    public int $priceRuleSelectCount = 0;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->count($query);

        return parent::prepare($query, $options);
    }

    #[\ReturnTypeWillChange]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $this->count($query);

        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    /** Mọi câu đọc `price_rules`, tên bảng có hay không có dấu quote. */
    private function count(string $query): void
    {
        if (preg_match('/\bfrom\s+[`"]?price_rules\b/i', $query) === 1) {
            $this->priceRuleSelectCount++;
        }
    }
}