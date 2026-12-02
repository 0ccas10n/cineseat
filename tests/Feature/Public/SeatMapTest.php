<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Tests\Support\TestResponse as Response;
use App\Tests\Feature\Models\ModelTestCase;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\QueryException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Trang sơ đồ ghế và API trạng thái ghế qua HTTP trên MySQL, port từ `ShowtimeControllerTest`.
 * Logic sắp ghế và trạng thái hiệu lực thuần nằm ở `SeatMapPresenterTest`. Số ghế trong ca (11, 12…)
 * là số logic, `$seatIds` đổi sang id thật. Fixture rollback cùng transaction của `ModelTestCase`.
 */
final class SeatMapTest extends ModelTestCase
{
    private PDO $pdo;
    private int $roomId;
    private int $seatTypeId;
    private int $movieId;
    /** @var array<int,int> số ghế logic => seats.id */
    private array $seatIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = $this->transactionPdo;
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $suffix = bin2hex(random_bytes(4));
        $this->pdo->prepare(
            "INSERT INTO cinemas (code, name, address, timezone, is_active, created_at, updated_at)
             VALUES (?, 'Rạp Kiểm Chứng', 'Test', 'Asia/Ho_Chi_Minh', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['SM-' . $suffix]);
        $this->pdo->prepare(
            "INSERT INTO rooms (cinema_id, code, name, row_count, col_count, layout_version, is_active,
                                created_at, updated_at)
             VALUES (?, 'A1', 'Phòng A1', 1, 1, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute([(int) $this->pdo->lastInsertId()]);
        $this->roomId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO seat_types (code, name, created_at, updated_at)
             VALUES (?, 'Standard', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['sm-' . $suffix]);
        $this->seatTypeId = (int) $this->pdo->lastInsertId();
        $this->movieId = $this->insertMovie('published');
    }

    // ==============================================================
    // Validate showtime_id — HTML 404, JSON 400, không query DB
    // ==============================================================

    #[DataProvider('invalidIdProvider')]
    public function testSeatsPageReturns404ForInvalidIdWithoutTouchingDatabase(array $query): void
    {
        $this->failQueries('from `showtimes`');

        $this->assertSame(404, $this->page($query)->getStatus());
    }

    public function testSeatsApiAlsoRejectsEveryNonBookableCombination(): void
    {
        // Cùng bộ điều kiện với `testSeatsPageReturns404ForShowtimeOutsideSalesWindow`,
        // nhưng qua API: bảo đảm hai route không lệch nhau trong việc chặn.
        foreach (self::notBookableProvider() as $label => $args) {
            [$movieStatus, $showtimeStatus, $salesOpen, $salesClose, $starts] = $args;

            $movieId = $this->insertMovie($movieStatus);
            $id = $this->insertShowtime($movieId, $showtimeStatus, $salesOpen, $salesClose, $starts);

            $response = $this->api((string) $id);

            $this->assertSame(404, $response->getStatus(), "API phải 404 cho ca: {$label}");
            $this->assertSame(
                ['ok' => false, 'error' => 'showtime_unavailable'],
                json_decode($response->getBody(), true),
                "API phải trả mã lỗi showtime_unavailable cho ca: {$label}"
            );
        }
    }

    #[DataProvider('invalidIdProvider')]
    public function testSeatsApiReturnsJson400ForInvalidIdWithoutTouchingDatabase(array $query): void
    {
        $this->failQueries('from `showtimes`');

        $response = $this->api($query);

        $this->assertSame(400, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type']);
        $this->assertSame(
            ['ok' => false, 'error' => 'invalid_request'],
            json_decode($response->getBody(), true)
        );
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalidIdProvider(): array
    {
        return [
            'thiếu'              => [[]],
            'rỗng'               => [['showtime_id' => '']],
            'mảng'               => [['showtime_id' => ['7']]],
            'không phải số'      => [['showtime_id' => 'abc']],
            'số thập phân'       => [['showtime_id' => '1.5']],
            'scientific notation'=> [['showtime_id' => '1e3']],
            'âm'                 => [['showtime_id' => '-5']],
            'không dương'        => [['showtime_id' => '0']],
            'chữ đệm'           => [['showtime_id' => '12abc']],
            'khoảng trắng'       => [['showtime_id' => ' 7']],
            'vượt int64'         => [['showtime_id' => '99999999999999999999']],
        ];
    }

    public function testSeatsApiReturns404WhenShowtimeIsNotBookable(): void
    {
        // Suất tồn tại nhưng ngoài cửa sổ bán (đã đóng bán) ⇒ 404.
        $movieId = $this->insertMovie('published');
        $id = $this->insertShowtime($movieId, 'open', -7200, -3600, 7200);

        $response = $this->api((string) $id);

        $this->assertSame(404, $response->getStatus());
        $this->assertSame(
            ['ok' => false, 'error' => 'showtime_unavailable'],
            json_decode($response->getBody(), true)
        );
    }

    // ==============================================================
    // Visibility — suất phải open + cửa sổ bán + chưa bắt đầu + phim published
    // ==============================================================

    #[DataProvider('notBookableProvider')]
    public function testSeatsPageReturns404ForShowtimeOutsideSalesWindow(
        string $movieStatus,
        string $showtimeStatus,
        ?int $salesOpenOffset,
        ?int $salesCloseOffset,
        ?int $startsOffset
    ): void {
        $movieId = $this->insertMovie($movieStatus);
        $id = $this->insertShowtime($movieId, $showtimeStatus, $salesOpenOffset, $salesCloseOffset, $startsOffset);

        $response = $this->page(['showtime_id' => (string) $id]);

        $this->assertSame(404, $response->getStatus(), 'Suất ngoài điều kiện bán phải 404');
    }

    /** @return array<string,array{0:string,1:string,2:?int,3:?int,4:?int}> */
    public static function notBookableProvider(): array
    {
        return [
            'draft'            => ['draft',   'open', -3600, 3600, 7200],
            'archived'         => ['archived', 'open', -3600, 3600, 7200],
            'suất draft'       => ['published', 'draft', -3600, 3600, 7200],
            'suất cancelled'   => ['published', 'cancelled', -3600, 3600, 7200],
            'suất closed'      => ['published', 'closed', -3600, 3600, 7200],
            'chưa mở bán'      => ['published', 'open', 3600, 7200, 10800],
            'đã đóng bán'      => ['published', 'open', -7200, -3600, 7200],
            'đã bắt đầu'       => ['published', 'open', -7200, -3600, -60],
            'sales_open NULL'  => ['published', 'open', null, 3600, 7200],
            'sales_close NULL' => ['published', 'open', -3600, null, 7200],
        ];
    }

    public function testSeatsPageAcceptsShowtimeAtExactBoundaryOfSalesWindow(): void
    {
        // sales_open_at = đúng "bây giờ" là ĐỦ điều kiện (`<=`).
        $movieId = $this->insertMovie('published');
        $id = $this->insertShowtime($movieId, 'open', 0, 3600, 7200);

        $response = $this->page(['showtime_id' => (string) $id]);

        $this->assertSame(200, $response->getStatus(), 'sales_open_at == asOf phải được phục vụ');
    }

    // ==============================================================
    // Inventory — 5 status, snapshot, lỗ hổng cột, rỗng
    // ==============================================================

    public function testSeatsPageRendersSeatFromSnapshotAndKeepsColumnGap(): void
    {
        $id = $this->insertBookableShowtime();
        // Cột 2 và 4 có ghế, cột 3 trống (hành lang) ⇒ phải giữ lỗ hổng.
        $this->insertSeat($id, 11, 'A1', 'A', 2, 'Standard', 75000, 'available');
        $this->insertSeat($id, 12, 'A2', 'A', 4, 'Standard', 75000, 'held');

        $body = $this->page(['showtime_id' => (string) $id])->getBody();

        $this->assertStringContainsString('A1', $body);
        $this->assertStringContainsString('A2', $body);
        $this->assertStringContainsString('Standard', $body);
        $this->assertStringContainsString('75.000', $body);
        // Lỗ hổng cột 3: mỗi ghế phải đặt đúng grid-column của snapshot.
        $this->assertStringContainsString('grid-column: 2;', $body);
        $this->assertStringContainsString('grid-column: 4;', $body);
        $this->assertStringNotContainsString('grid-column: 3;', $body);
    }

    public function testSeatsPageShowsEmptyStateWhenInventoryIsEmpty(): void
    {
        $id = $this->insertBookableShowtime();
        // Suất hợp lệ nhưng KHÔNG có ghế ⇒ 200 + empty state, KHÔNG phải hết ghế.

        $response = $this->page(['showtime_id' => (string) $id]);

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('Chưa có dữ liệu ghế cho suất này', $response->getBody());
    }

    public function testSeatsApiReturnsSameStructureWhenInventoryIsEmpty(): void
    {
        $id = $this->insertBookableShowtime();

        $response = $this->api((string) $id);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(
            ['ok' => true, 'showtime_id' => (int) $id, 'seats' => []],
            json_decode($response->getBody(), true),
            'JSON phải giữ nguyên cấu trúc khi seats rỗng'
        );
    }

    #[DataProvider('statusProvider')]
    public function testSeatsApiMarksOnlyAvailableAsSelectable(string $status, bool $selectable): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, $status);

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame($selectable, $payload['seats'][0]['selectable']);
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function statusProvider(): array
    {
        return [
            'available'      => ['available', true],
            'held'           => ['held', false],
            'pending_payment'=> ['pending_payment', false],
            'sold'           => ['sold', false],
            'blocked'        => ['blocked', false],
        ];
    }

    public function testSeatsPageDoesNotEnableSelectionForNonAvailableStatus(): void
    {
        $id = $this->insertBookableShowtime();
        // `held` còn hạn thì khoá; ghế quá hạn hiện `available` đã kiểm ở integration và presenter.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'held');

        $body = $this->page(['showtime_id' => (string) $id])->getBody();

        $this->assertMatchesRegularExpression(
            '/<button[^>]*data-seat-id="' . $this->seatIds[11] . '"[^>]*disabled/s',
            $body,
            'Ghế held còn hạn phải không chọn được'
        );
        $this->assertStringNotContainsString('data-hold-id', $body);
        $this->assertOwnershipNeverRendered(
            fn (): string => $this->page(['showtime_id' => (string) $id])->getBody(),
            $id,
            11
        );
    }

    public function testSeatsApiReturnsOnlyPublicColumns(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'pending_payment');

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(
            ['seat_id', 'code', 'row_label', 'col_index', 'row_index', 'seat_type', 'price_vnd', 'status', 'status_label', 'selectable'],
            array_keys($payload['seats'][0]),
            'JSON không được chứa cột ownership/secret'
        );
        $this->assertStringNotContainsString('hold_id', (string) json_encode($payload));
        $this->assertStringNotContainsString('booking_id', (string) json_encode($payload));
        $this->assertOwnershipNeverRendered(fn (): string => $this->api((string) $id)->getBody(), $id, 11);
    }

    public function testSeatsPageEscapesHtmlComingFromSnapshot(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, '<script>"x"', 'A', 1, '"><img src=x>', 75000, 'available');

        $body = $this->page(['showtime_id' => (string) $id])->getBody();

        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringNotContainsString('<img src=x>', $body);
    }

    public function testSeatsApiReturnsHtmlCharactersAsJsonDataNotMarkup(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, '<script>(1)', 'A', 1, 'Standard', 75000, 'available');

        $response = $this->api((string) $id);
        $payload = $this->decode($response);

        // JSON phải mang NGUYÊN VĂN dữ liệu: client chịu trách nhiệm dựng DOM
        // an toàn (textContent). Rút sạch ký tự ở server sẽ làm hỏng dữ liệu.
        // Rủi ro thật nằm ở chỗ ghép chuỗi HTML — xem test view escape bên dưới.
        $this->assertSame('<script>(1)', $payload['seats'][0]['code']);
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type']);
    }

    public function testSeatsPageOrdersNumericRowLabelsNaturallyNotLexicographically(): void
    {
        $id = $this->insertBookableShowtime();
        // Cố tình chèn theo thứ tự khiến so sánh CHUỗI xếp sai: 10, 11, rồi 2.
        $this->insertSeat($id, 51, 'R10', '10', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 52, 'R11', '11', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 53, 'R2', '2', 1, 'Standard', 75000, 'available');

        $body = $this->page(['showtime_id' => (string) $id])->getBody();

        $this->assertSame(
            ['R2', 'R10', 'R11'],
            $this->seatCodesInRenderOrder($body),
            'Hàng 2 phải đứng trước 10, 11 (thứ tự tự nhiên, không phải so sánh chuỗi)'
        );
    }

    public function testSeatsApiUsesSameNaturalRowOrderAsThePage(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 51, 'R10', '10', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 52, 'R11', '11', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 53, 'R2', '2', 1, 'Standard', 75000, 'available');

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(
            ['2', '10', '11'],
            array_column($payload['seats'], 'row_label'),
            'JSON phải cùng thứ tự hàng với HTML để JS dựng lưới khớp'
        );
    }

    public function testSeatsApiSortsSeatsInsideRowByColumnThenSeatId(): void
    {
        $id = $this->insertBookableShowtime();
        // Cùng hàng, cột bằng nhau phải phân định bằng `seat_id` (tất định).
        $this->insertSeat($id, 71, 'B3', 'B', 3, 'Standard', 75000, 'available');
        $this->insertSeat($id, 72, 'B1', 'B', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 73, 'B2', 'B', 2, 'Standard', 75000, 'available');

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame([1, 2, 3], array_column($payload['seats'], 'col_index'));
        $this->assertSame(['B1', 'B2', 'B3'], array_column($payload['seats'], 'code'));
    }

    public function testSeatsApiOrderIsStableAcrossRepeatedLoads(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 81, 'R10', '10', 2, 'Standard', 75000, 'available');
        $this->insertSeat($id, 82, 'R10b', '10', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 83, 'R2', '2', 1, 'Standard', 75000, 'available');

        $first = $this->decode($this->api((string) $id));
        $second = $this->decode($this->api((string) $id));

        $this->assertSame(
            $first['seats'],
            $second['seats'],
            'Cùng dữ liệu phải cho cùng thứ tự ở mọi lần tải (refresh không nhảy ghế)'
        );
    }

    public function testSeatsApiKeepsOriginalRowLabelAndColumnIndexUnchanged(): void
    {
        $id = $this->insertBookableShowtime();
        // Sắp lại KHÔNG được đổi nhãn gốc hay cột gốc.
        $this->insertSeat($id, 91, 'C10', '10', 7, 'Standard', 75000, 'available');
        $this->insertSeat($id, 92, 'C2', '2', 3, 'VIP', 120000, 'available');

        $payload = $this->decode($this->api((string) $id));

        $byCode = array_column($payload['seats'], null, 'code');
        $this->assertSame('10', $byCode['C10']['row_label'], 'Nhãn gốc phải giữ nguyên');
        $this->assertSame(7, $byCode['C10']['col_index'], 'col_index phải giữ nguyên');
        $this->assertSame('2', $byCode['C2']['row_label']);
        $this->assertSame(3, $byCode['C2']['col_index']);
    }

    public function testSeatsPageOrdersMixedAlphaAndNumericLabelsDeterministically(): void
    {
        $id = $this->insertBookableShowtime();
        // Nhãn trộn chữ-số: thứ tự tự nhiên xử lý `2` < `10` < `A` < `B`.
        $this->insertSeat($id, 61, 'M10', '10', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 62, 'M2', '2', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 63, 'MB', 'B', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 64, 'MA', 'A', 1, 'Standard', 75000, 'available');

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(
            ['2', '10', 'A', 'B'],
            array_column($payload['seats'], 'row_label'),
            'Thứ tự tự nhiên phải xác định với nhãn trộn chữ và số'
        );
    }

    // ==============================================================
    // row_index_snapshot — chọn chế độ sắp hàng cho CẢ suất
    // ==============================================================

    public function testSnapshotRowIndexWinsWhenLabelOrderIsInverted(): void
    {
        $id = $this->insertBookableShowtime();
        // Nhãn và vị trí vật lý NGƯỢC nhau: hàng `A` thực ra đứng sau hàng `C`.
        // Sắp theo nhãn sẽ ra A,B,C — sai hình hạng phòng.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available', null, null, null, 3);
        $this->insertSeat($id, 12, 'B1', 'B', 1, 'Standard', 75000, 'available', null, null, null, 2);
        $this->insertSeat($id, 13, 'C1', 'C', 1, 'Standard', 75000, 'available', null, null, null, 1);

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(
            ['C', 'B', 'A'],
            array_column($payload['seats'], 'row_label'),
            'Snapshot nhất quán thì thứ tự hàng theo row_index, không theo nhãn'
        );
        $this->assertSame([1, 2, 3], array_column($payload['seats'], 'row_index'));
    }

    public function testSnapshotRowIndexKeepsColumnGapViaColIndex(): void
    {
        $id = $this->insertBookableShowtime();
        // Cột 2 vắng (hành lang) — khoảng trống CỘT phải giữ, độc lập về việc
        // hàng được sắp bằng snapshot hay bằng nhãn.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available', null, null, null, 2);
        $this->insertSeat($id, 13, 'A3', 'A', 3, 'Standard', 75000, 'available', null, null, null, 2);

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame([1, 3], array_column($payload['seats'], 'col_index'), 'Cột thiếu phải để lỗ hổng');
    }

    public function testAllNullSnapshotKeepsPreviousNaturalLabelOrder(): void
    {
        $id = $this->insertBookableShowtime();
        // Toàn NULL = inventory cũ. `row_index` của `seats` không có trong dữ
        // liệu này, nên hành vi phải y hệt trước batch: tự nhiên theo nhãn.
        $this->insertSeat($id, 51, 'R10', '10', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 52, 'R11', '11', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 53, 'R2', '2', 1, 'Standard', 75000, 'available');

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(['2', '10', '11'], array_column($payload['seats'], 'row_label'));
        $this->assertSame(
            [null, null, null],
            array_column($payload['seats'], 'row_index'),
            'NULL phải giữ nguyên null, KHÔNG đổi thành -1 hoặc 0'
        );
    }

    public function testMixedNullAndNonNullFallsBackForWholeShowtime(): void
    {
        $id = $this->insertBookableShowtime();
        // Chỉ MỘT ghế thiếu snapshot. Không được so chéo giữa index và nhãn:
        // cả suất phải theo nhãn (A, B), không được lấy B đứng trước A.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available', null, null, null, 1);
        $this->insertSeat($id, 12, 'B1', 'B', 1, 'Standard', 75000, 'available', null, null, null, 5);
        $this->insertSeat($id, 13, 'C1', 'C', 1, 'Standard', 75000, 'available');

        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(
            ['A', 'B', 'C'],
            array_column($payload['seats'], 'row_label'),
            'Trộn NULL/không-NULL ⇒ fallback TOÀN suất về thứ tự nhãn'
        );
        $this->assertSame([1, 5, null], array_column($payload['seats'], 'row_index'));
    }

    public function testSameLabelWithDifferentRowIndexFallsBackForWholeShowtime(): void
    {
        $id = $this->insertBookableShowtime();
        // Cùng nhãn `A` nhưng hai giá trị index khác nhau ⇒ snapshot mâu thuẫn.
        // Không được tác `A` thành hai hàng, và không được áp một index bừa.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available', null, null, null, 1);
        $this->insertSeat($id, 12, 'A2', 'A', 2, 'Standard', 75000, 'available', null, null, null, 2);

        $body = $this->page(['showtime_id' => (string) $id])->getBody();
        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(['A1', 'A2'], $this->seatCodesInRenderOrder($body), 'Hành vi cũ: sắp theo cột');
        $this->assertSame([1, 2], array_column($payload['seats'], 'col_index'));
        $this->assertSame(
            1,
            substr_count($body, 'aria-label="Hàng ghế A"'),
            'Một nhóm hàng `A` — KHÔNG tách thành hai hàng chỉ vì index lệch'
        );
    }

    public function testDifferentLabelsSharingOneRowIndexFallsBackForWholeShowtime(): void
    {
        $id = $this->insertBookableShowtime();
        // Hai NHÓM hàng khác nhãn cùng mang `row_index = 1` ⇒ snapshot mâu
        // thuẫn. Không được gộp `A` và `B` thành một hàng.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available', null, null, null, 1);
        $this->insertSeat($id, 21, 'B1', 'B', 1, 'Standard', 75000, 'available', null, null, null, 1);

        $body = $this->page(['showtime_id' => (string) $id])->getBody();

        $this->assertSame(
            ['A1', 'B1'],
            $this->seatCodesInRenderOrder($body),
            'Hai nhãn khác nhau phải là HAI hàng, không gộp chỉ vì cùng row_index'
        );
        $this->assertSame(1, substr_count($body, 'aria-label="Hàng ghế A"'));
        $this->assertSame(1, substr_count($body, 'aria-label="Hàng ghế B"'));
    }

    public function testHtmlAndJsonUseSameRowOrderWhenSnapshotApplies(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available', null, null, null, 3);
        $this->insertSeat($id, 13, 'A2', 'A', 2, 'Standard', 75000, 'available', null, null, null, 3);
        $this->insertSeat($id, 21, 'B1', 'B', 1, 'Standard', 75000, 'available', null, null, null, 2);
        $this->insertSeat($id, 31, 'C1', 'C', 1, 'Standard', 75000, 'available', null, null, null, 1);

        $body = $this->page(['showtime_id' => (string) $id])->getBody();
        $payload = $this->decode($this->api((string) $id));

        $this->assertSame(
            ['C1', 'B1', 'A1', 'A2'],
            $this->seatCodesInRenderOrder($body),
            'DOM order phải khớp thứ tự hiển thị để mũi tên điều hướng đúng'
        );
        $this->assertSame(
            array_column($payload['seats'], 'code'),
            $this->seatCodesInRenderOrder($body),
            'HTML và JSON phải cùng một thứ tự'
        );
        // Trong hàng `A`: cột 1 rồi cột 2 (row_index giống nhau không được gộp).
        $this->assertMatchesRegularExpression(
            '/\bstyle="grid-column:\s*1;\s*"/',
            $this->buttonTagFor($body, 11),
            'Khoảng trống cột: ghế ở cột 1 phải giữ grid-column 1'
        );
        $this->assertMatchesRegularExpression(
            '/\bstyle="grid-column:\s*2;\s*"/',
            $this->buttonTagFor($body, 13),
            'Khoảng trống cột: ghế ở cột 2 phải giữ grid-column 2'
        );
    }

    public function testSnapshotRowOrderIsStableAcrossRepeatedLoads(): void
    {
        $id = $this->insertBookableShowtime();
        // Nhãn tự nhiên và snapshot cho thứ tự KHÁC nhau, để chắc thứ tự ra
        // là do snapshot chứ không phải do tình cờ trùng với nhãn.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available', null, null, null, 3);
        $this->insertSeat($id, 12, 'A2', 'A', 2, 'Standard', 75000, 'available', null, null, null, 3);
        $this->insertSeat($id, 21, 'B1', 'B', 1, 'Standard', 75000, 'available', null, null, null, 2);
        $this->insertSeat($id, 31, 'C1', 'C', 1, 'Standard', 75000, 'available', null, null, null, 1);

        $first = $this->decode($this->api((string) $id));
        $second = $this->decode($this->api((string) $id));

        $this->assertSame(
            $first['seats'],
            $second['seats'],
            'Refresh không được nhảy ghế khi thứ tự do snapshot quyết định'
        );
    }

    // ==============================================================
    // Lỗi DB
    // ==============================================================

    public function testSeatsPageReturns503WhenShowtimeQueryFails(): void
    {
        $response = $this->failQueries('from `showtimes`')->page(['showtime_id' => '1']);

        $this->assertSame(503, $response->getStatus());
        $this->assertStringNotContainsString('SQLSTATE', $response->getBody());
        $this->assertStringNotContainsString('super-secret-password-XYZ', $response->getBody());
        // Lỗi KHÔNG được giả thành 404 hay empty state.
        $this->assertStringNotContainsString('Chưa có dữ liệu ghế', $response->getBody());
    }

    public function testSeatsApiReturnsJson503WhenShowtimeQueryFails(): void
    {
        $response = $this->failQueries('from `showtimes`')->api('1');

        $this->assertSame(503, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type']);
        $this->assertSame(
            ['ok' => false, 'error' => 'service_unavailable'],
            json_decode($response->getBody(), true)
        );
        $this->assertStringNotContainsString('SQLSTATE', $response->getBody());
        $this->assertStringNotContainsString('super-secret-password-XYZ', $response->getBody());
    }

    public function testSeatsApiReturnsJson503WhenSeatQueryFails(): void
    {
        // Truy vấn suất OK, truy vấn ghế mới lỗi — bằng chứng 2 đường lỗi tách biệt.
        $id = $this->insertBookableShowtime();
        $this->failQueries('from `showtime_seats`');

        $response = $this->api((string) $id);

        $this->assertSame(503, $response->getStatus());
        $this->assertSame(
            ['ok' => false, 'error' => 'service_unavailable'],
            json_decode($response->getBody(), true)
        );
    }

    public function testSeatsPageReturns503WhenSeatQueryFails(): void
    {
        $id = $this->insertBookableShowtime();
        $this->failQueries('from `showtime_seats`');

        $response = $this->page(['showtime_id' => (string) $id]);

        $this->assertSame(503, $response->getStatus());
        $this->assertStringNotContainsString('Chưa có dữ liệu ghế', $response->getBody());
    }

    // ==============================================================
    // Ca mới của P5
    // ==============================================================

    public function test_status_with_other_case_renders_unknown_not_500(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'Blocked');

        $seat = $this->decode($this->api((string) $id))['seats'][0];
        $page = $this->page(['showtime_id' => (string) $id]);

        $this->assertSame(['Blocked', 'Không rõ', false], [$seat['status'], $seat['status_label'], $seat['selectable']]);
        $this->assertSame(200, $page->getStatus());
        $this->assertStringContainsString('seat-locked', $this->buttonTagFor($page->getBody(), 11));
    }

    public function test_api_json_bytes_unescaped_unicode_and_slashes(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'Ghế/1', 'A', 1, 'Thường', 75000, 'available');

        $body = $this->api((string) $id)->getBody();

        $this->assertSame(
            '{"ok":true,"showtime_id":' . $id . ',"seats":[{"seat_id":' . $this->seatIds[11]
                . ',"code":"Ghế/1","row_label":"A","col_index":1,"row_index":null,"seat_type":"Thường",'
                . '"price_vnd":75000,"status":"available","status_label":"Trống","selectable":true}]}',
            $body
        );
    }

    public function test_id_beyond_int64_is_rejected_before_any_query(): void
    {
        $this->failQueries('from `showtimes`');

        $this->assertSame(404, $this->page(['showtime_id' => '9223372036854775808'])->getStatus());
        $response = $this->api('9223372036854775808');
        $this->assertSame(400, $response->getStatus());
        $this->assertSame('{"ok":false,"error":"invalid_request"}', $response->getBody());
    }

    public function test_largest_int64_id_is_valid_but_unknown(): void
    {
        $response = $this->api('9223372036854775807');

        $this->assertSame(404, $response->getStatus());
        $this->assertSame('{"ok":false,"error":"showtime_unavailable"}', $response->getBody());
    }

    /** `seat-map.js` đọc các id và `data-*` này; jsdom dùng HTML tự viết nên không bắt được lệch. */
    public function test_page_keeps_selectors_used_by_seat_map_js(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available');

        $body = $this->page(['showtime_id' => (string) $id])->getBody();

        foreach ([
            'id="seat-reload"', 'id="seat-status"', 'id="seat-message"', 'id="seat-selection"', 'id="hold-panel"',
            'data-showtime-id="' . $id . '"', 'data-hold-api="/api/holds"', 'id="hold-state"', 'id="hold-submit"',
            'id="hold-release" hidden', 'id="hold-countdown" hidden', 'class="seat-row"',
            'data-seat-id="' . $this->seatIds[11] . '"', 'data-status="available"', 'data-price="75000"',
            'src="/assets/js/seat-map.js"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $body, $needle);
        }
    }

    public function test_summary_sits_in_the_sticky_bar_after_the_map(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available');

        $body = $this->page(['showtime_id' => (string) $id])->getBody();

        $last = -1;
        foreach (['class="seat-stage"', 'class="seat-map"', 'class="seat-bar"', 'id="seat-selection"', 'id="hold-panel"'] as $needle) {
            $position = strpos($body, $needle);
            $this->assertNotFalse($position, $needle);
            $this->assertGreaterThan($last, $position, $needle);
            $last = $position;
        }
        $this->assertStringContainsString('container-xxl', $body);

        // Thứ tự chuỗi chưa đủ: sơ đồ nằm trong khung sơ đồ, hai khối tóm tắt nằm trong thanh dính đáy.
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $body);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        foreach ([
            '//div[@class="seat-stage"]/div[@class="seat-map-frame"]/div[@class="seat-map"]',
            '//div[@class="seat-bar"]/div[@class="seat-bar-inner"]/ul[@id="seat-selection"]',
            '//div[@class="seat-bar"]/div[@class="seat-bar-inner"]/section[@id="hold-panel"]',
        ] as $query) {
            $this->assertSame(1, $xpath->query($query)->length, $query);
        }
    }

    // ==============================================================
    // Helper
    // ==============================================================

    /**
 * Mã ghế theo đúng thứ tự xuất hiện trong HTML render.
 *
 * Đọc từ HTML chứ không từ payload: đây là thứ tự người dùng thực sự thấy
 * trên lưới, nên nó mới chứng minh được view không sắp lại ngược.
 *
 * @return list<string>
 */
private function seatCodesInRenderOrder(string $html): array
{
    preg_match_all('/<span class="seat-code">([^<]*)<\/span>/', $html, $matches);

    return array_map(
        static fn(string $code): string => html_entity_decode($code, ENT_QUOTES, 'UTF-8'),
        $matches[1] ?? []
    );
}

/**
 * Thẻ `<button>` mở chứa `data-seat-id="$seatId"` — dùng để assert thuộc tính
 * render (vd `grid-column`) mà không phụ thuộc cách xuống dòng/indent trong view.
 */
private function buttonTagFor(string $html, int $seatId): string
{
    preg_match('/<button\b[^>]*data-seat-id="' . $this->seatIds[$seatId] . '"[^>]*>/', $html, $m);

    return $m[0] ?? '';
}

    /** @param array<string,mixed> $query */
    private function page(array $query): Response
    {
        return $this->send('/showtimes/seats', $query);
    }

    /** @param array<string,mixed>|string $query chuỗi là `showtime_id` */
    private function api(array|string $query): Response
    {
        return $this->send('/api/showtime-seats', is_array($query) ? $query : ['showtime_id' => $query]);
    }

    /** @param array<string,mixed> $query */
    private function send(string $path, array $query): Response
    {
        $response = $this->get($path . ($query === [] ? '' : '?' . http_build_query($query)));

        return new Response(
            $response->getStatusCode(),
            ['Content-Type' => (string) $response->headers->get('Content-Type')],
            (string) $response->getContent()
        );
    }

    /** Câu SQL chứa `$fragment` ném lỗi mang chuỗi bí mật giả. */
    private function failQueries(string $fragment): static
    {
        $this->connection->beforeExecuting(static function (string $sql, array $bindings) use ($fragment): void {
            if (str_contains($sql, $fragment)) {
                throw new QueryException('mysql', $sql, $bindings, new PDOException(
                    'SQLSTATE[HY000] secret-db super-secret-password-XYZ'
                ));
            }
        });

        return $this;
    }

    /** @return array<string,mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        $this->assertIsArray($decoded, 'Body phải là JSON hợp lệ');

        return $decoded;
    }

    /**
     * Đổi ghế sang một hold (và đơn) khác rồi render lại: body giống hệt từng byte nghĩa là không
     * giá trị ownership nào đi ra ngoài, dù ở attribute, text hay JSON.
     *
     * @param \Closure(): string $render
     */
    private function assertOwnershipNeverRendered(\Closure $render, int $showtimeId, int $seatId): void
    {
        $before = $render();
        $owner = $this->pdo->query(
            'SELECT hold_id, booking_id FROM showtime_seats WHERE seat_id = ' . $this->seatIds[$seatId]
        )->fetch();
        $this->assertNotNull($owner['hold_id'], 'Ca phải dùng ghế đang có chủ.');

        $holdId = $this->createHold($showtimeId, '2099-01-01 00:00:00.000000');
        $bookingId = $owner['booking_id'] === null ? null : $this->createBooking($showtimeId, $holdId);
        $this->pdo->prepare('UPDATE showtime_seats SET hold_id = ?, booking_id = ? WHERE seat_id = ?')
            ->execute([$holdId, $bookingId, $this->seatIds[$seatId]]);
        $after = $render();

        $this->assertNotSame((int) $owner['hold_id'], $holdId);
        $this->assertSame($before, $after);
        $this->assertStringNotContainsString('sm-hold-', $after);
        $this->assertStringNotContainsString('sm-bk-', $after);
    }

    private function createHold(int $showtimeId, string $expiresAt): int
    {
        $this->pdo->prepare(
            "INSERT INTO seat_holds (public_code, showtime_id, status, expires_at, hard_expires_at,
                                     created_at, updated_at)
             VALUES (?, ?, 'active', ?, '2099-01-02 00:00:00.000000', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['sm-hold-' . bin2hex(random_bytes(6)), $showtimeId, $expiresAt]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createBooking(int $showtimeId, ?int $holdId): int
    {
        $this->pdo->prepare(
            "INSERT INTO bookings (public_code, showtime_id, hold_id, customer_name, customer_email,
                                   subtotal_vnd, total_vnd, status, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, 'Khách', 'khach@example.com', 75000, 75000, 'pending_payment',
                     '2099-01-01 00:00:00.000000', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['sm-bk-' . bin2hex(random_bytes(6)), $showtimeId, $holdId]);

        return (int) $this->pdo->lastInsertId();
    }

    public function test_page_never_renders_hold_or_booking_of_pending_seat(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'pending_payment');
        $this->assertNotNull($this->pdo->query(
            'SELECT booking_id FROM showtime_seats WHERE seat_id = ' . $this->seatIds[11]
        )->fetchColumn() ?: null, 'Ca phải có cả hold lẫn đơn để bắt rò rỉ hai giá trị.');

        $this->assertOwnershipNeverRendered(
            fn (): string => $this->page(['showtime_id' => (string) $id])->getBody(),
            $id,
            11
        );
    }

    private function insertMovie(string $status = 'published'): int
    {
        $this->pdo->prepare(
            "INSERT INTO movies (slug, title, duration_minutes, status, created_at, updated_at)
             VALUES (?, 'Phim Kiểm Chứng', 100, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
        )->execute(['sm-' . bin2hex(random_bytes(6)), $status]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertBookableShowtime(): int
    {
        return $this->insertShowtime($this->movieId, 'open', -3600, 3600, 7200);
    }

    /**
     * @param int|null $salesOpenOffset  giây so với "bây giờ", null = NULL
     * @param int|null $salesCloseOffset giây so với "bây giờ", null = NULL
     * @param int|null $startsOffset     giây so với "bây giờ"
     */
    private function insertShowtime(
        int $movieId,
        string $status,
        ?int $salesOpenOffset,
        ?int $salesCloseOffset,
        ?int $startsOffset
    ): int {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $starts = $now->modify(sprintf('%+d seconds', $startsOffset ?? 7200));

        $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 100, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([
            $movieId,
            $this->roomId,
            $this->at($starts),
            $this->at($starts->modify('+2 hours')),
            $this->at($starts->modify('+150 minutes')),
            $salesOpenOffset === null ? null : $this->at($now->modify(sprintf('%+d seconds', $salesOpenOffset))),
            $salesCloseOffset === null ? null : $this->at($now->modify(sprintf('%+d seconds', $salesCloseOffset))),
            'Phim Kiểm Chứng',
            $status,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Ghế vật lý + dòng inventory; trạng thái cần giữ chỗ/đơn thì tạo bản ghi thật cho FK và CHECK. */
    private function insertSeat(
        int $showtimeId,
        int $seatId,
        string $code,
        string $rowLabel,
        int $colIndex,
        string $seatType,
        int $price,
        string $status,
        ?int $holdId = null,
        ?int $bookingId = null,
        ?string $expiresAt = null,
        ?int $rowIndex = null
    ): void {
        $number = count($this->seatIds) + 1;
        $this->pdo->prepare(
            'INSERT INTO seats (room_id, seat_type_id, code, row_label, row_index, col_index, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([$this->roomId, $this->seatTypeId, 'P' . $number, 'P', $number]);
        $this->seatIds[$seatId] = (int) $this->pdo->lastInsertId();

        $holdId = null;
        $bookingId = null;
        if (in_array($status, ['held', 'pending_payment'], true)) {
            $expiresAt ??= '2099-01-01 00:00:00.000000';
            $holdId = $this->createHold($showtimeId, $expiresAt);
        } else {
            $expiresAt = null;
        }
        if (in_array($status, ['pending_payment', 'sold'], true)) {
            $bookingId = $this->createBooking($showtimeId, $holdId);
        }

        $this->pdo->prepare(
            'INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id, seat_code_snapshot,
                    row_label_snapshot, col_index_snapshot, row_index_snapshot, seat_type_snapshot, price_vnd,
                    status, hold_id, booking_id, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        )->execute([
            $showtimeId, $this->seatIds[$seatId], $this->roomId, $this->seatTypeId, $code, $rowLabel, $colIndex,
            $rowIndex, $seatType, $price, $status, $holdId, $bookingId, $expiresAt,
        ]);
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }
}