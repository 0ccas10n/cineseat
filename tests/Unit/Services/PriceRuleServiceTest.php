<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services;

use App\Services\PriceRuleService;
use App\Services\Pricing\IndeterminatePriceException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\SQLiteConnection;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * Unit test cho hợp đồng `PriceRuleService::resolve()`.
 *
 * Dữ liệu: SQLite in-memory với schema tối thiểu ĐÚNG TÊN CỘT của
 * `price_rules` thật. Không đụng MySQL, không phụ thuộc seed.
 *
 * Policy repo: "Unit mock không phải bằng chứng thay đổi DB" — kiểm chứng
 * collation/kiểu cột thật thuộc `tests/Integration/Pricing/PriceRuleServiceTest.php`.
 */
final class PriceRuleServiceTest extends TestCase
{
    private const CINEMA = 7;
    private const SEAT_TYPE = 3;
    private const FORMAT = '2D';
    private const TZ = 'Asia/Ho_Chi_Minh';

    private PDO $pdo;
    private PriceRuleService $service;
    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->pdo = new PriceRuleQueryCountingPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Kiểu cột SQLite tương ứng: TIME → TEXT, DATETIME(6) → TEXT,
        // SMALLINT UNSIGNED / BIGINT → INTEGER.
        // Cột price_vnd cố ý KHÔNG khai báo affinity trong SQLite: MySQL BIGINT
        // ép kiểu sẵn ở server, còn unit test cần đưa được giá trị hỏng kiểu TEXT
        // (vd '75.000') để chứng minh service tự phòng vệ, không tin dữ liệu.
        $this->pdo->exec(
            'CREATE TABLE price_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cinema_id INTEGER NOT NULL,
                seat_type_id INTEGER NOT NULL,
                format TEXT NOT NULL,
                valid_from TEXT,
                valid_until TEXT,
                weekday_mask INTEGER,
                local_start_time TEXT,
                local_end_time TEXT,
                price_vnd,
                priority INTEGER NOT NULL,
                is_active INTEGER NOT NULL
            )'
        );

        $this->service = new PriceRuleService(new SQLiteConnection($this->pdo));
    }

    /**
     * Chèn 1 rule. Mặc định bỏ trống mọi chiều lọc để candidate luôn khớp thời gian.
     */
    private function rule(array $overrides = []): int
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

        return (int) $this->pdo->lastInsertId();
    }

    /** Thời điểm tuỳ ý theo giờ rạp. */
    private function local(string $when, string $tz = self::TZ): DateTimeImmutable
    {
        return new DateTimeImmutable($when, new DateTimeZone($tz));
    }

    private function resolve(DateTimeImmutable $startsAt, string $tz = self::TZ): int
    {
        return $this->service->resolve(self::CINEMA, self::SEAT_TYPE, self::FORMAT, $startsAt, $tz);
    }

    // ================= cận UTC, microsecond, timezone =================

    public function testValidWindowIsHalfOpenOnUtcBoundaryWithMicroseconds(): void
    {
        $from = '2026-06-01 03:00:00.000000';  // 10:00 ICT
        $until = '2026-06-01 04:00:00.000000'; // 11:00 ICT
        $this->rule(['valid_from' => $from, 'valid_until' => $until, 'price_vnd' => 90000]);

        // Mốc ngay trên cận mở → khớp.
        $this->assertSame(90000, $this->resolve($this->local('2026-06-01 10:00:00.000000')));
        // Vi mô giây ngay trước cận mở → không khớp.
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-01 09:59:59.999999'));
        });
        // Ngay trên cận đóng → KHÔNG khớp (nửa mở).
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-01 11:00:00.000000'));
        });
    }

    public function testValidFromBoundIsInclusiveAndUntilBoundExclusive(): void
    {
        $this->rule(['valid_from' => '2026-06-01 03:00:00.000000', 'price_vnd' => 11111]);
        $this->assertSame(11111, $this->resolve($this->local('2026-06-01 10:00:00.000000')));
    }

    public function testNullBoundsMeanUnbounded(): void
    {
        $this->rule(['price_vnd' => 55555]);

        $this->assertSame(55555, $this->resolve($this->local('2020-01-01 08:00:00')));
        $this->assertSame(55555, $this->resolve($this->local('2099-12-31 23:59:59')));
    }

    // ===== khoảng hiệu lực: hai cận có mặt phải thỏa from < until =====

    public function testEqualValidityBoundsAreBrokenConfiguration(): void
    {
        // Khoảng rỗng: vì [from, until) nửa mở nên không khớp mốc nào. Âm thầm bỏ
        // qua sẽ khiến rule hỏng biến mất và giá rơi xuống rule khác.
        $this->rule([
            'valid_from' => '2026-06-01 03:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);

        try {
            // Mốc nằm đúng bằng cả hai cận.
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Hai cận bằng nhau phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('valid_from = valid_until', $e->context()['problem']);
        }
    }

    public function testValidityBoundsReversedIsBrokenConfiguration(): void
    {
        $this->rule([
            'valid_from' => '2026-06-01 04:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('valid_from > valid_until phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('valid_from', $e->context()['problem']);
            $this->assertStringContainsString('>', $e->context()['problem']);
        }
    }

    public function testMicrosecondDifferenceInBoundsIsRespectedNotRounded(): void
    {
        // Chênh 1 microsecond: vẫn là khoảng hợp lệ, và mốc nằm trong đó phải khớp.
        $this->rule([
            'valid_from' => '2026-06-01 03:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000001',
            'price_vnd' => 61616,
        ]);

        $this->assertSame(61616, $this->resolve($this->local('2026-06-01 10:00:00.000000')));
    }

    public function testMicrosecondApartReversedBoundsAreStillBroken(): void
    {
        // Chênh đúng 1 microsecond nhưng ngược thứ tự → hỏng, không được coi là hợp lệ
        // vì "gần như bằng nhau".
        $this->rule([
            'valid_from' => '2026-06-01 03:00:00.000001',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Sai thứ tự dù chỉ chênh 1 microsecond vẫn phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testBrokenWindowIsReportedEvenWhenInstantIsOutsideThatWindow(): void
    {
        // Rule sạch trùng format/chiều cơ bản có giá riêng.
        $this->rule(['price_vnd' => 75000, 'priority' => 0]);
        // Rule hỏng nhưng khoảng hiệu lực nằm HOÀN TOÀN NGOÀI mốc đang resolve
        // (mốc là 10:00; rule chỉ hiệu lực quanh 03:00 và bị đảo cận).
        $this->rule([
            'valid_from' => '2026-06-01 04:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
            'price_vnd' => 120000,
        ]);

        // Hợp đồng: kiểm cấu hình TRƯỚC lọc thời gian → phải báo lỗi, không trả 75000.
        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Candidate hỏng nằm ngoài thời điểm vẫn phải báo lỗi');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testSingleNullValidityBoundIsAllowed(): void
    {
        // Chỉ một cận có mặt là hợp lệ (không giới hạn một phía) — KHÔNG phải hỏng.
        $this->rule(['valid_from' => '2026-06-01 03:00:00.000000', 'price_vnd' => 31313]);
        $this->assertSame(31313, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testSameInstantInDifferentTimezoneGivesSameResult(): void
    {
        // 2026-06-03 là THỨ TƯ → bit 2 = 0b100.
        $this->rule(['weekday_mask' => 1 << 2, 'price_vnd' => 12345]);

        $ict = new DateTimeImmutable('2026-06-03 10:00:00', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $utc = $ict->setTimezone(new DateTimeZone('UTC'));
        $tokyo = $ict->setTimezone(new DateTimeZone('Asia/Tokyo'));

        // Cùng MỘT instant, biểu diễn ở 3 timezone khác nhau → cùng kết quả.
        $this->assertSame(12345, $this->resolve($ict));
        $this->assertSame(12345, $this->resolve($utc));
        $this->assertSame(12345, $this->resolve($tokyo));
    }

    public function testServerTimezoneDoesNotChangeResult(): void
    {
        $this->rule(['local_start_time' => '22:00:00', 'local_end_time' => '02:00:00', 'price_vnd' => 88888]);

        $original = date_default_timezone_get();

        try {
            foreach (['UTC', 'Asia/Tokyo', 'America/New_York', 'Pacific/Kiritimati'] as $serverTz) {
                date_default_timezone_set($serverTz);
                // 23:00 Chủ Nhật ICT = 16:00 UTC cùng ngày.
                $this->assertSame(
                    88888,
                    $this->resolve($this->local('2026-06-07 23:00:00')),
                    "Server timezone {$serverTz} không được đổi kết quả"
                );
            }
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function testInvalidTimezoneIsRejectedWithoutServerFallback(): void
    {
        $this->rule();

        $this->expectException(InvalidArgumentException::class);
        $this->service->resolve(
            self::CINEMA,
            self::SEAT_TYPE,
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            'Không/Pha_Time_Zone'
        );
    }

    public function testInvalidIdsAndEmptyFormatAreRejected(): void
    {
        $this->rule();

        $at = $this->local('2026-06-01 10:00:00');

        try {
            $this->service->resolve(0, self::SEAT_TYPE, self::FORMAT, $at, self::TZ);
            $this->fail('cinemaId = 0 phải bị từ chối');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('cinemaId', $e->getMessage());
        }

        try {
            $this->service->resolve(self::CINEMA, 0, self::FORMAT, $at, self::TZ);
            $this->fail('seatTypeId = 0 phải bị từ chối');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('seatTypeId', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->service->resolve(self::CINEMA, self::SEAT_TYPE, '', $at, self::TZ);
    }

    // ================= weekday_mask =================

    public function testWeekdayMaskNullMatchesEveryDay(): void
    {
        $this->rule(['weekday_mask' => null, 'price_vnd' => 10000]);

        $this->assertSame(10000, $this->resolve($this->local('2026-06-01 10:00:00'))); // Thứ 2
        $this->assertSame(10000, $this->resolve($this->local('2026-06-07 10:00:00'))); // CN
    }

    public function testWeekdayMaskZeroMatchesNoDay(): void
    {
        $this->rule(['weekday_mask' => 0, 'price_vnd' => 10000]);

        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-01 10:00:00'));
        });
    }

    /**
     * bit 0 = Thứ Hai … bit 6 = Chủ Nhật — quét từng ngày trong tuần.
     */
    public function testEveryWeekdayBitMapsToIsoWeekday(): void
    {
        // 2026-06-01 là Thứ Hai; 7 ngày liên tiếp phủ hết tuần.
        for ($offset = 0; $offset < 7; $offset++) {
            $day = new DateTimeImmutable('2026-06-01 10:00:00', new DateTimeZone(self::TZ))
                ->modify("+{$offset} days");
            $bit = 1 << $offset;

            $this->rule(['weekday_mask' => $bit, 'price_vnd' => 20000 + $offset]);
            $this->assertSame(
                20000 + $offset,
                $this->resolve($day),
                "Bit {$offset} phải ứng với {$day->format('D')}"
            );
        }
    }

    public function testWeekdayBitDoesNotMatchOtherDaysOfTheSameWeek(): void
    {
        // Chỉ bật bit Thứ Tư (0b100); các ngày khác trong tuần không khớp.
        $this->rule(['weekday_mask' => 1 << 2, 'price_vnd' => 4242]);

        $this->assertSame(4242, $this->resolve($this->local('2026-06-03 10:00:00'))); // Thứ 4
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-02 10:00:00')); // Thứ 3
        });
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-07 10:00:00')); // Chủ Nhật
        });
    }

    public function testWeekdayMaskOutOfRangeIsBrokenConfiguration(): void
    {
        $this->rule(['weekday_mask' => 128]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('mask ngoài miền phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('weekday_mask', $e->context()['problem']);
        }
    }

    // ================= cặp giờ =================

    public function testBothTimeBoundsNullMeansNoTimeFilter(): void
    {
        $this->rule(['local_start_time' => null, 'local_end_time' => null, 'price_vnd' => 31415]);

        $this->assertSame(31415, $this->resolve($this->local('2026-06-01 03:00:00')));
        $this->assertSame(31415, $this->resolve($this->local('2026-06-01 23:00:00')));
    }

    public function testSingleNullTimeBoundIsBrokenConfiguration(): void
    {
        $this->rule(['local_start_time' => '09:00:00', 'local_end_time' => null]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Chỉ một đầu NULL phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('NULL', $e->context()['problem']);
        }
    }

    public function testEqualTimeBoundsAreBrokenConfiguration(): void
    {
        $this->rule(['local_start_time' => '09:00:00', 'local_end_time' => '09:00:00']);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Hai đầu bằng nhau phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('local_start_time = local_end_time', $e->context()['problem']);
        }
    }

    public function testTimeWindowIsHalfOpen(): void
    {
        $this->rule(['local_start_time' => '09:00:00', 'local_end_time' => '17:00:00', 'price_vnd' => 4242]);

        $this->assertSame(4242, $this->resolve($this->local('2026-06-01 09:00:00')));
        $this->assertSame(4242, $this->resolve($this->local('2026-06-01 16:59:59')));
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-01 08:59:59'));
        });
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-01 17:00:00'));
        });
    }

    public function testOvernightWindowMatchesBeforeAndAfterMidnight(): void
    {
        $this->rule(['local_start_time' => '22:00:00', 'local_end_time' => '02:00:00', 'price_vnd' => 99999]);

        // Sau 22:00 cùng ngày.
        $this->assertSame(99999, $this->resolve($this->local('2026-06-01 22:00:00')));
        $this->assertSame(99999, $this->resolve($this->local('2026-06-01 23:59:59')));
        // Trước 02:00 sáng hôm sau.
        $this->assertSame(99999, $this->resolve($this->local('2026-06-02 00:00:00')));
        $this->assertSame(99999, $this->resolve($this->local('2026-06-02 01:59:59')));
        // Ngoài khoảng.
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-02 02:00:00'));
        });
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-01 12:00:00'));
        });
    }

    /**
     * Hợp đồng: weekday theo NGÀY ĐỊA PHƯƠNG THỰC TẾ của startsAt.
     * Chủ Nhật 23:00 khớp; Thứ Hai 01:00 (sau nửa đêm) KHÔNG khớp.
     */
    public function testWeekdayUsesActualLocalDateEvenForOvernightWindow(): void
    {
        $this->rule([
            'weekday_mask' => 0b1000000, // Chủ Nhật
            'local_start_time' => '22:00:00',
            'local_end_time' => '02:00:00',
            'price_vnd' => 77777,
        ]);

        // 2026-06-07 là Chủ Nhật.
        $this->assertSame(77777, $this->resolve($this->local('2026-06-07 23:00:00')));
        // 2026-06-08 là Thứ Hai, 01:00 nằm trong khoảng giờ nhưng SAI ngày.
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-08 01:00:00'));
        });
    }

    public function testNonClockTimeValueIsBrokenConfigurationNotSilentlyIgnored(): void
    {
        // MySQL TIME cho phép 838:59:59 — KHÔNG phải giờ trong ngày.
        $this->rule(['local_start_time' => '838:59:59', 'local_end_time' => '01:00:00']);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('TIME ngoài 24h phải ném chứ không bị bỏ qua');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('local_start_time', $e->context()['problem']);
        }
    }

    // ================= priority =================

    public function testHighestPriorityWins(): void
    {
        $this->rule(['price_vnd' => 75000, 'priority' => 0]);
        $this->rule(['price_vnd' => 90000, 'priority' => 10]);

        $this->assertSame(90000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testTwoRulesAtTopPriorityIsIndeterminate(): void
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

    public function testTieAtTopPriorityIsIndeterminateEvenWithSamePrice(): void
    {
        $this->rule(['price_vnd' => 75000, 'priority' => 5]);
        $this->rule(['price_vnd' => 75000, 'priority' => 5]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Đồng hạng dù cùng giá vẫn phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::TIE, $e->reason());
        }
    }

    public function testTieAtLowerPriorityDoesNotInvalidateUniqueTopRule(): void
    {
        // 2 rule ĐỒNG HẠNG ở priority 1, nhưng có 1 rule duy nhất ở priority 5.
        $this->rule(['price_vnd' => 75000, 'priority' => 0]);
        $this->rule(['price_vnd' => 60000, 'priority' => 1]);
        $this->rule(['price_vnd' => 65000, 'priority' => 1]);
        $this->rule(['price_vnd' => 99000, 'priority' => 5]);

        // Rule duy nhất ở ĐỈNH thắng; đồng hạng ở mức thấp không được vô hiệu hoá nó.
        $this->assertSame(99000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testNegativePriorityIsAllowedAndBeatsLowerValues(): void
    {
        $this->rule(['price_vnd' => 10000, 'priority' => -5]);
        $this->rule(['price_vnd' => 20000, 'priority' => -1]);

        $this->assertSame(20000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    // ================= cấu hình hỏng vs thiếu giá =================

    public function testBrokenRuleDoesNotSilentlyFallBackToAnotherPrice(): void
    {
        // Rule ưu tiên CAO hơn nhưng hỏng → phải ném, không rơi xuống giá 75000.
        $this->rule(['price_vnd' => 75000, 'priority' => 0]);
        $this->rule(['price_vnd' => 120000, 'priority' => 9, 'weekday_mask' => 200]);

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('Rule hỏng phải ném chứ không fallback');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testInactiveRuleDoesNotBlockResolve(): void
    {
        $this->rule(['price_vnd' => 75000, 'priority' => 0, 'is_active' => 0]);
        $this->rule(['price_vnd' => 45000, 'priority' => 0]);

        $this->assertSame(45000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testInactiveBrokenRuleDoesNotBlockResolve(): void
    {
        // Rule hỏng nhưng đã tắt → không được chặn resolve.
        $this->rule(['is_active' => 0, 'weekday_mask' => 500]);
        $this->rule(['price_vnd' => 45000]);

        $this->assertSame(45000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testOtherCinemaAndSeatTypeDoNotBlockResolve(): void
    {
        // Rạp khác / loại ghế khác, kể cả khi cấu hình hỏng.
        $this->rule(['cinema_id' => 999, 'weekday_mask' => 500]);
        $this->rule(['seat_type_id' => 888, 'weekday_mask' => 500]);
        $this->rule(['price_vnd' => 45000]);

        $this->assertSame(45000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    // ================= tiền =================

    public function testZeroPriceFromValidRuleIsAValidPrice(): void
    {
        $this->rule(['price_vnd' => 0]);

        $this->assertSame(0, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testZeroPriceAtTopPriorityBeatsHigherPriorityLowerPrice(): void
    {
        $this->rule(['price_vnd' => 90000, 'priority' => 0]);
        $this->rule(['price_vnd' => 0, 'priority' => 3]);

        $this->assertSame(0, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testNoMatchingRuleIsMissingNotZero(): void
    {
        $this->rule(['price_vnd' => 0, 'weekday_mask' => 0b0000001]); // chỉ Thứ 2

        try {
            $this->resolve($this->local('2026-06-03 10:00:00')); // Thứ 4
            $this->fail('Thiếu rule phải ném, không trả 0');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }
    }

    public function testNonNumericPriceIsBrokenConfiguration(): void
    {
        // SQLite lưu TEXT được; giá trị này không phải số nguyên VND.
        $this->pdo->exec(
            "INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
             VALUES (7, 3, '2D', '75.000', 0, 1)"
        );

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('price_vnd không phải số nguyên phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testNegativePriceIsBrokenConfiguration(): void
    {
        $this->pdo->exec(
            "INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
             VALUES (7, 3, '2D', '-1000', 0, 1)"
        );

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('price_vnd âm phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testPriceBeyondInt64IsRejectedBeforeCast(): void
    {
        // Vượt PHP_INT_MAX: kiểm phải bằng CHỮA SỐ, không phải sau cast.
        $this->pdo->exec(
            "INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
             VALUES (7, 3, '2D', '99999999999999999999', 0, 1)"
        );

        try {
            $this->resolve($this->local('2026-06-01 10:00:00'));
            $this->fail('price_vnd vượt miền int phải ném');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertStringContainsString('miền int PHP', $e->context()['problem']);
        }
    }

    public function testMaxInt64PriceIsAccepted(): void
    {
        $this->pdo->exec(
            "INSERT INTO price_rules (cinema_id, seat_type_id, format, price_vnd, priority, is_active)
             VALUES (7, 3, '2D', '9223372036854775807', 0, 1)"
        );

        $this->assertSame(PHP_INT_MAX, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    // ================= format =================

    public function testFormatMatchIsCaseSensitive(): void
    {
        $this->rule(['format' => '2D', 'price_vnd' => 75000]);
        $this->rule(['format' => '2d', 'price_vnd' => 11111]);

        $this->assertSame(75000, $this->resolve($this->local('2026-06-01 10:00:00')));
    }

    public function testFormatIsNotTrimmedOrNormalised(): void
    {
        $this->rule(['format' => ' 2D', 'price_vnd' => 22222]);
        $this->rule(['format' => '2D ', 'price_vnd' => 33333]);

        // ' 2D' khớp đúng rule ' 2D' — KHÔNG bị trim về '2D' rồi lấy nhầm giá.
        $this->assertSame(22222, $this->service->resolve(
            self::CINEMA,
            self::SEAT_TYPE,
            ' 2D',
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        ));
        $this->assertSame(33333, $this->service->resolve(
            self::CINEMA,
            self::SEAT_TYPE,
            '2D ',
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        ));
        // '2D' không được khớp 2 rule có khoảng trắng.
        $this->assertThrowsMissing(function (): void {
            $this->resolve($this->local('2026-06-01 10:00:00'));
        });
    }

    public function testUnknownFormatIsMissingNotRejected(): void
    {
        $this->rule(['format' => '2D']);

        $this->assertThrowsMissing(function (): void {
            $this->service->resolve(
                self::CINEMA,
                self::SEAT_TYPE,
                'IMAX-LASER',
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
        });
    }

    // ================= API batch: resolveForSeatTypes =================

    public function testBatchReturnsMapOfAllSeatTypesIncludingZeroPrice(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => 4, 'price_vnd' => 120000]);
        $this->rule(['seat_type_id' => 5, 'price_vnd' => 0]);

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [3, 4, 5],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame([3 => 75000, 4 => 120000, 5 => 0], $prices);
    }

    public function testBatchSeatTypeWithoutCandidateIsMissing(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);

        // Seat type 4 không có candidate ⇒ MISSING, và KHÔNG bị bỏ khỏi map.
        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [3, 4],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->fail('Loại ghế thiếu candidate phải ném MISSING');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
            $this->assertSame(4, $e->context()['seat_type_id']);
        }
    }

    public function testBatchTieInOneSeatTypeFailsWholeCall(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000, 'priority' => 5]);
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 90000, 'priority' => 5]);
        $this->rule(['seat_type_id' => 4, 'price_vnd' => 120000]);

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [3, 4],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->fail('TIE ở một loại ghế phải làm hỏng cả batch');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::TIE, $e->reason());
            $this->assertSame(3, $e->context()['seat_type_id']);
        }
    }

    public function testBatchBrokenRuleInOneSeatTypeFailsWholeCall(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        $this->rule([
            'seat_type_id' => 4,
            'valid_from' => '2026-06-01 04:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [3, 4],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->fail('Rule hỏng ở một loại ghế phải làm hỏng cả batch');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
            $this->assertSame(4, $e->context()['seat_type_id']);
        }
    }

    public function testBatchRuleOfOtherSeatTypeDoesNotDisturbResolvingGroup(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        // Rule của seat type 4 hỏng cấu hình → KHÔNG được nhiễu nhóm 3.
        $this->rule(['seat_type_id' => 4, 'weekday_mask' => 255]);

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [3],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame([3 => 75000], $prices);
    }

    public function testBatchBrokenRuleOutsideTimeWindowStillFails(): void
    {
        // Rule hỏng nằm NGOÀI khoảng hiệu lực vẫn phải báo BROKEN_RULE —
        // cấu hình được kiểm TRƯỚC khi xét thời gian.
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        $this->rule([
            'seat_type_id' => 4,
            'valid_from' => '2026-06-01 04:00:00.000000',
            'valid_until' => '2026-06-01 03:00:00.000000',
        ]);

        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [3, 4],
                self::FORMAT,
                $this->local('2026-07-01 10:00:00'), // ngoài cả khoảng của rule 3
                self::TZ
            );
            $this->fail('Rule hỏng ngoài khoảng thời gian vẫn phải báo lỗi');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::BROKEN_RULE, $e->reason());
        }
    }

    public function testBatchKeepsExactFormatMatch(): void
    {
        $this->rule(['seat_type_id' => 3, 'format' => '2D', 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => 3, 'format' => '2d', 'price_vnd' => 11111]);
        $this->rule(['seat_type_id' => 4, 'format' => '2D', 'price_vnd' => 120000]);

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [3, 4],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame([3 => 75000, 4 => 120000], $prices);
    }

    public function testBatchKeepsHalfOpenTimeBoundary(): void
    {
        $this->rule([
            'seat_type_id' => 3,
            'valid_from' => '2026-06-01 03:00:00.000000',
            'valid_until' => '2026-06-01 04:00:00.000000',
            'price_vnd' => 90000,
        ]);

        $atOpen = $this->local('2026-06-01 10:00:00.000000');
        $atClose = $this->local('2026-06-01 11:00:00.000000');

        $this->assertSame(
            [3 => 90000],
            $this->service->resolveForSeatTypes(self::CINEMA, [3], self::FORMAT, $atOpen, self::TZ)
        );

        try {
            $this->service->resolveForSeatTypes(self::CINEMA, [3], self::FORMAT, $atClose, self::TZ);
            $this->fail('Cận đóng là nửa mở');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
        }
    }

    public function testBatchDeduplicatesAndSortsSeatTypeIds(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => 4, 'price_vnd' => 120000]);

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [4, 3, 4],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        // Trùng bị loại, ID tăng dần.
        $this->assertSame([3 => 75000, 4 => 120000], $prices);
    }

    /**
     * Hợp đồng chọn lỗi xác định: khi nhiều loại ghế cùng lỗi, exception LUÔN
     * thuộc loại ghế có ID nhỏ nhất, bất kể thứ tự ID caller truyền vào.
     *
     * Đây là kiểm tra hợp đồng (publisher rollback + log phải xác định được),
     * KHÔNG phải test hàm `sort()`: thứ tự đầu vào cố tình không tăng dần.
     *
     * Fixture: 3 = BROKEN_RULE (rule hỏng cấu hình), 5 = MISSING (không có
     * candidate), 7 = TIE (hai rule cùng `priority`). Ba lỗi khác nhau ⇒ nếu
     * service chỉ "chạy theo thứ tự mảng" thì kết quả sẽ đổi theo thứ tự
     * input và test này bắt được ngay.
     */
    public function testBatchReportsSmallestFailingSeatTypeIdRegardlessOfInputOrder(): void
    {
        // Seat type 3: có rule hỏng cấu hình (weekday_mask ngoài 0..127).
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => 3, 'weekday_mask' => 255]);

        // Seat type 5: không có candidate ⇒ MISSING.

        // Seat type 7: hai rule cùng priority ⇒ TIE.
        $this->rule(['seat_type_id' => 7, 'price_vnd' => 120000, 'priority' => 5]);
        $this->rule(['seat_type_id' => 7, 'price_vnd' => 130000, 'priority' => 5]);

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

        foreach ([[3, 5, 7], [7, 5, 3], [7, 3, 5], [5, 7, 3]] as $order) {
            $e = $report($order);
            $this->assertSame(
                3,
                $e->context()['seat_type_id'],
                'Lỗi phải thuộc seat type nhỏ nhất, input [' . implode(', ', $order) . ']'
            );
            $this->assertSame(
                IndeterminatePriceException::BROKEN_RULE,
                $e->reason(),
                'Reason phải theo seat type nhỏ nhất, input [' . implode(', ', $order) . ']'
            );
        }

        // Bỏ seat type 3 khỏi lời gọi ⇒ lỗi phải chuyển sang loại ghế nhỏ
        // nhất CÒN LẠI (5 ⇒ MISSING), chứng minh không hard-code một ID.
        $e = $report([7, 5]);
        $this->assertSame(5, $e->context()['seat_type_id']);
        $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());

        $e = $report([7]);
        $this->assertSame(7, $e->context()['seat_type_id']);
        $this->assertSame(IndeterminatePriceException::TIE, $e->reason());
    }

    public function testBatchRejectsInvalidSeatTypeId(): void
    {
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
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('seatTypeId', $e->getMessage());
            }
        }
    }

    public function testBatchWithEmptySeatTypeListReturnsEmptyMapWithoutQuery(): void
    {
        $this->rule(['price_vnd' => 75000]);
        $this->pdo->priceRuleSelectCount = 0;

        $prices = $this->service->resolveForSeatTypes(
            self::CINEMA,
            [],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame([], $prices);
        $this->assertSame(0, $this->pdo->priceRuleSelectCount, 'Danh sách rỗng không được query');
    }

    public function testBatchFetchesCandidatesExactlyOnceForAllSeatTypes(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        $this->rule(['seat_type_id' => 4, 'price_vnd' => 120000]);
        $this->rule(['seat_type_id' => 5, 'price_vnd' => 0]);
        $this->pdo->priceRuleSelectCount = 0;

        $this->service->resolveForSeatTypes(
            self::CINEMA,
            [3, 4, 5],
            self::FORMAT,
            $this->local('2026-06-01 10:00:00'),
            self::TZ
        );

        $this->assertSame(
            1,
            $this->pdo->priceRuleSelectCount,
            'Batch phải đọc candidate bằng ĐÚNG MỘT SELECT cho mọi loại ghế'
        );
    }

    public function testBatchSingleSeatTypeMatchesResolveBehaviour(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);
        $startsAt = $this->local('2026-06-01 10:00:00');

        $batch = $this->service->resolveForSeatTypes(self::CINEMA, [3], self::FORMAT, $startsAt, self::TZ);
        $single = $this->service->resolve(self::CINEMA, 3, self::FORMAT, $startsAt, self::TZ);

        $this->assertSame([3 => $single], $batch);
    }

    public function testBatchDoesNotOwnCallerTransaction(): void
    {
        $this->rule(['seat_type_id' => 3, 'price_vnd' => 75000]);

        $this->pdo->beginTransaction();
        try {
            $this->service->resolveForSeatTypes(
                self::CINEMA,
                [3],
                self::FORMAT,
                $this->local('2026-06-01 10:00:00'),
                self::TZ
            );
            $this->assertTrue($this->pdo->inTransaction(), 'Batch không được commit transaction của caller');

            try {
                $this->service->resolveForSeatTypes(
                    self::CINEMA,
                    [999],
                    self::FORMAT,
                    $this->local('2026-06-01 10:00:00'),
                    self::TZ
                );
                $this->fail('Seat type không có candidate phải ném');
            } catch (IndeterminatePriceException $e) {
                $this->assertSame(IndeterminatePriceException::MISSING, $e->reason());
            }

            $this->assertTrue(
                $this->pdo->inTransaction(),
                'Batch ném lỗi không được rollback transaction của caller'
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    // ================= helper =================

    private function assertThrowsMissing(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Phải ném IndeterminatePriceException (MISSING)');
        } catch (IndeterminatePriceException $e) {
            $this->assertSame(
                IndeterminatePriceException::MISSING,
                $e->reason(),
                'Lý do phải là MISSING, không phải hỏng cấu hình hay đồng hạng'
            );
        }
    }
}

/**
 * PDO đếm số lần SELECT trên `price_rules` — seam test cho bằng chứng "batch
 * chỉ fetch candidate một lần". Seam ở TẦNG KẾT NỐI (đếm `prepare`), không
 * thêm hook vào production code.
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