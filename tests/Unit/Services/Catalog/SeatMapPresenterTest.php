<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services\Catalog;

use App\Services\Catalog\SeatMapPresenter;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Logic trạng thái và sắp ghế, port từ phần thuần của `ShowtimeControllerTest`. */
final class SeatMapPresenterTest extends TestCase
{
    private SeatMapPresenter $presenter;

    protected function setUp(): void
    {
        $this->presenter = new SeatMapPresenter();
    }

    public static function statusProvider(): array
    {
        return [
            'available'       => ['available', true, 'Trống'],
            'held'            => ['held', false, 'Tạm bận'],
            'pending_payment' => ['pending_payment', false, 'Chờ thanh toán'],
            'sold'            => ['sold', false, 'Đã bán'],
            'blocked'         => ['blocked', false, 'Bị chặn'],
            'lệch hoa thường' => ['Available', false, 'Không rõ'],
        ];
    }

    #[DataProvider('statusProvider')]
    public function testOnlyAvailableIsSelectable(string $status, bool $selectable, string $label): void
    {
        $seat = $this->sorted([$this->seat(11, 'A1', 'A', 1, status: $status)])[0];

        $this->assertSame($selectable, $seat['selectable']);
        $this->assertSame($label, $seat['status_label']);
        $this->assertSame($status, $seat['status']);
    }

    public function testSeatExposesOnlyPublicColumns(): void
    {
        $row = $this->seat(11, 'A1', 'A', 1, status: 'held') + ['hold_id' => 55, 'booking_id' => 77, 'expires_at' => null];

        $seat = $this->sorted([$row])[0];

        $this->assertSame(
            ['seat_id', 'code', 'row_label', 'col_index', 'row_index', 'seat_type', 'price_vnd', 'status', 'status_label', 'selectable'],
            array_keys($seat),
            'JSON không được chứa cột ownership/secret'
        );
        $this->assertStringNotContainsString('55', (string) json_encode($seat));
        $this->assertStringNotContainsString('77', (string) json_encode($seat));
    }

    public function testSeatKeepsHtmlCharactersAsData(): void
    {
        $seat = $this->sorted([$this->seat(11, '<script>alert(1)</script>', 'A', 1)])[0];

        $this->assertSame('<script>alert(1)</script>', $seat['code']);
    }

    public static function expiryProvider(): iterable
    {
        foreach (['held', 'pending_payment'] as $status) {
            yield "$status hạn đúng asOf" => [$status, '2026-06-01 12:00:00.000001', 'available'];
            yield "$status quá hạn" => [$status, '2000-01-01 00:00:00.000000', 'available'];
            yield "$status còn 1 micro giây" => [$status, '2026-06-01 12:00:00.000002', $status];
            yield "$status không có hạn" => [$status, null, $status];
        }
        yield 'sold không đổi' => ['sold', '2000-01-01 00:00:00.000000', 'sold'];
        yield 'blocked không đổi' => ['blocked', '2000-01-01 00:00:00.000000', 'blocked'];
        yield 'Held lệch hoa thường' => ['Held', '2000-01-01 00:00:00.000000', 'Held'];
    }

    #[DataProvider('expiryProvider')]
    public function testEffectiveStatusExpiresAtAsOf(string $status, ?string $expiresAt, string $expected): void
    {
        // Múi giờ khác UTC để chắc mốc được đổi về UTC trước khi so.
        $asOf = new DateTimeImmutable('2026-06-01 19:00:00.000001', new DateTimeZone('Asia/Ho_Chi_Minh'));

        $rows = $this->presenter->withEffectiveStatus(
            [['status' => $status, 'expires_at' => $expiresAt]],
            $asOf
        );

        $this->assertSame($expected, $rows[0]['status']);
    }

    public function testNumericRowLabelsSortNaturallyInBothOutputs(): void
    {
        $rows = [$this->seat(51, 'R10', '10', 1), $this->seat(52, 'R11', '11', 1), $this->seat(53, 'R2', '2', 1)];

        $this->assertSame(['R2', 'R10', 'R11'], $this->groupedCodes($rows), 'Hàng 2 phải đứng trước 10, 11');
        $this->assertSame(['2', '10', '11'], array_column($this->sorted($rows), 'row_label'));
        $this->assertSame(
            [null, null, null],
            array_column($this->sorted($rows), 'row_index'),
            'NULL phải giữ nguyên null, KHÔNG đổi thành -1 hoặc 0'
        );
    }

    public function testSeatsInsideRowSortByColumnThenSeatId(): void
    {
        $seats = $this->sorted([
            $this->seat(71, 'B3', 'B', 3), $this->seat(72, 'B1', 'B', 1), $this->seat(73, 'B2', 'B', 2),
        ]);

        $this->assertSame([1, 2, 3], array_column($seats, 'col_index'));
        $this->assertSame(['B1', 'B2', 'B3'], array_column($seats, 'code'));
        $this->assertSame(
            [1, 2],
            array_column($this->sorted([$this->seat(2, 'y', 'B', 1), $this->seat(1, 'x', 'B', 1)]), 'seat_id')
        );
    }

    public function testOrderDoesNotDependOnInputOrderAndKeepsLabelAndColumn(): void
    {
        $rows = [$this->seat(91, 'C10', '10', 7), $this->seat(92, 'C2', '2', 3)];

        $this->assertSame($this->sorted($rows), $this->sorted(array_reverse($rows)));
        $byCode = array_column($this->sorted($rows), null, 'code');
        $this->assertSame('10', $byCode['C10']['row_label']);
        $this->assertSame(7, $byCode['C10']['col_index']);
        $this->assertSame('2', $byCode['C2']['row_label']);
        $this->assertSame(3, $byCode['C2']['col_index']);
    }

    public function testMixedAlphaAndNumericLabelsAreDeterministic(): void
    {
        $seats = $this->sorted([
            $this->seat(61, 'M10', '10', 1), $this->seat(62, 'M2', '2', 1),
            $this->seat(63, 'MB', 'B', 1), $this->seat(64, 'MA', 'A', 1),
        ]);

        $this->assertSame(['2', '10', 'A', 'B'], array_column($seats, 'row_label'));
        $this->assertSame(
            ['A', 'a'],
            array_column($this->sorted([$this->seat(1, 'x', 'a', 1), $this->seat(2, 'y', 'A', 1)]), 'row_label')
        );
    }

    public function testConsistentSnapshotRowIndexWinsOverLabelOrder(): void
    {
        $rows = [
            $this->seat(11, 'A1', 'A', 1, rowIndex: 3), $this->seat(13, 'A2', 'A', 2, rowIndex: 3),
            $this->seat(21, 'B1', 'B', 1, rowIndex: 2), $this->seat(31, 'C1', 'C', 1, rowIndex: '1'),
        ];

        $this->assertTrue($this->presenter->useSnapshotRowIndex($rows));
        $this->assertSame(['C1', 'B1', 'A1', 'A2'], $this->groupedCodes($rows));
        $this->assertSame(['C1', 'B1', 'A1', 'A2'], array_column($this->sorted($rows), 'code'));
        $this->assertSame([1, 2, 3, 3], array_column($this->sorted($rows), 'row_index'));
        $this->assertSame($this->sorted($rows), $this->sorted(array_reverse($rows)));
    }

    public function testColumnGapIsKeptWithSnapshot(): void
    {
        $seats = $this->sorted([
            $this->seat(11, 'A1', 'A', 1, rowIndex: 2), $this->seat(13, 'A3', 'A', 3, rowIndex: 2),
        ]);

        $this->assertSame([1, 3], array_column($seats, 'col_index'), 'Cột thiếu phải để lỗ hổng');
    }

    public function testMixedNullAndNonNullFallsBackForWholeShowtime(): void
    {
        $rows = [
            $this->seat(11, 'A1', 'A', 1, rowIndex: 1), $this->seat(12, 'B1', 'B', 1, rowIndex: 5),
            $this->seat(13, 'C1', 'C', 1),
        ];

        $this->assertFalse($this->presenter->useSnapshotRowIndex($rows));
        $this->assertSame(['A', 'B', 'C'], array_column($this->sorted($rows), 'row_label'));
        $this->assertSame([1, 5, null], array_column($this->sorted($rows), 'row_index'));
    }

    public function testSameLabelWithDifferentRowIndexFallsBack(): void
    {
        $rows = [$this->seat(11, 'A1', 'A', 1, rowIndex: 1), $this->seat(12, 'A2', 'A', 2, rowIndex: 2)];

        $this->assertFalse($this->presenter->useSnapshotRowIndex($rows));
        $this->assertSame(['A1', 'A2'], $this->groupedCodes($rows), 'Hành vi cũ: sắp theo cột');
        $this->assertCount(1, $this->groupRows($rows), 'Một nhóm hàng `A`, không tách vì index lệch');
    }

    public function testDifferentLabelsSharingOneRowIndexFallsBack(): void
    {
        $rows = [$this->seat(11, 'A1', 'A', 1, rowIndex: 1), $this->seat(21, 'B1', 'B', 1, rowIndex: 1)];

        $this->assertFalse($this->presenter->useSnapshotRowIndex($rows));
        $this->assertSame(['A1', 'B1'], $this->groupedCodes($rows));
        $this->assertSame(['A', 'B'], array_column($this->groupRows($rows), 'row_label'));
    }

    public static function invalidRowIndexProvider(): iterable
    {
        yield 'không' => [0];
        yield 'âm' => [-1];
        yield 'vượt SMALLINT' => [65536];
        yield 'chuỗi lạ' => ['1.5'];
    }

    #[DataProvider('invalidRowIndexProvider')]
    public function testOutOfDomainRowIndexFallsBackAndBecomesNull(mixed $rowIndex): void
    {
        $rows = [$this->seat(11, 'A1', 'A', 1, rowIndex: $rowIndex)];

        $this->assertFalse($this->presenter->useSnapshotRowIndex($rows));
        $this->assertNull($this->sorted($rows)[0]['row_index']);
    }

    public function testShowtimeAndPageTitle(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        try {
            $showtime = $this->presenter->showtime([
                'id' => '4', 'movie_title_snapshot' => 'Phim A', 'starts_at' => '2026-06-01 17:00:00.000000',
                'duration_minutes_snapshot' => '90', 'cinema_name' => 'Rạp', 'room_code' => 'R1',
                'format' => null, 'language' => 'vi',
            ]);
            $this->assertSame([
                'id' => 4, 'title' => 'Phim A', 'starts_at_display' => '00:00 02/06/2026', 'duration_minutes' => 90,
                'cinema_name' => 'Rạp', 'room_code' => 'R1', 'format' => '', 'language' => 'vi',
            ], $showtime);
            $this->assertSame('', $this->presenter->showtime(['starts_at' => 'x'])['starts_at_display']);
        } finally {
            date_default_timezone_set($previous);
        }
        $this->assertSame('Chọn ghế — Phim A', $this->presenter->pageTitle(['movie_title_snapshot' => ' Phim A ']));
        $this->assertSame('Chọn ghế — CINEVERSE', $this->presenter->pageTitle(['movie_title_snapshot' => ' ']));
        $this->assertSame(
            'Choose seats — Phim A',
            $this->presenter->pageTitle(['movie_title_snapshot' => 'Phim A'], 'Choose seats')
        );
    }

    /** @return array<string,mixed> */
    private function seat(
        int $seatId,
        string $code,
        string $rowLabel,
        int $col,
        string $status = 'available',
        mixed $rowIndex = null
    ): array {
        return [
            'seat_id' => $seatId, 'seat_code_snapshot' => $code, 'row_label_snapshot' => $rowLabel,
            'col_index_snapshot' => $col, 'seat_type_snapshot' => 'Standard', 'price_vnd' => 75000,
            'status' => $status, 'row_index_snapshot' => $rowIndex,
        ];
    }

    /** Thứ tự JSON của API: cùng cách chọn chế độ như controller. */
    private function sorted(array $rows): array
    {
        return $this->presenter->sorted($rows, $this->presenter->useSnapshotRowIndex($rows));
    }

    /** Nhóm hàng của trang HTML. */
    private function groupRows(array $rows): array
    {
        return $this->presenter->groups($rows, $this->presenter->useSnapshotRowIndex($rows));
    }

    /** @return list<string> */
    private function groupedCodes(array $rows): array
    {
        return array_column(array_merge(...array_column($this->groupRows($rows), 'seats')), 'code');
    }
}
