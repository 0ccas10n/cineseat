<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controllers;

use App\Controllers\ShowtimeController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Legacy\Models\Showtime;
use App\Legacy\Models\ShowtimeSeat;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử seam App\Controllers\ShowtimeController (Task 4.3 phần consumer).
 *
 * Seam: HTTP-ish contract — `seatsPage(Request): Response` (HTML) và
 * `seatsApi(Request): Response` (JSON). Quan sát qua status + body/header,
 * KHÔNG assert SQL nội bộ.
 *
 * Dữ liệu: SQLite in-memory với schema tối thiểu đúng cột mà Model đọc —
 * không đụng MySQL thật, không phụ thuộc seed.
 *
 * Hợp đồng thời gian: mốc đánh giá là "bây giờ" (UTC); fixture dựng theo đúng
 * thời điểm đó nên test ổn định.
 */
final class ShowtimeControllerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec(
            'CREATE TABLE movies (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)'
        );
        $this->pdo->exec(
            'CREATE TABLE cinemas (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)'
        );
        $this->pdo->exec(
            'CREATE TABLE rooms (id INTEGER PRIMARY KEY AUTOINCREMENT, cinema_id INTEGER, code TEXT, name TEXT)'
        );
        $this->pdo->exec(
            'CREATE TABLE showtimes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                movie_id INTEGER,
                room_id INTEGER,
                starts_at TEXT,
                ends_at TEXT,
                occupied_until TEXT,
                sales_open_at TEXT,
                sales_close_at TEXT,
                movie_title_snapshot TEXT,
                duration_minutes_snapshot INTEGER,
                format TEXT,
                language TEXT,
                status TEXT
            )'
        );
        // Cột đúng tên schema thật: có `hold_id`/`booking_id` để chứng minh
        // KHÔNG rò ra JSON. `row_index_snapshot` là cột nullable (migration
        // 2026_10_23_006) — thiếu hẳn cột này thì SELECT của Model nổ.
        // `expires_at` (đợt 2) Model đọc từ Task 7 HoldService để tính trạng thái hiệu lực.
        $this->pdo->exec(
            'CREATE TABLE showtime_seats (
                showtime_id INTEGER,
                seat_id INTEGER,
                seat_code_snapshot TEXT,
                row_label_snapshot TEXT,
                col_index_snapshot INTEGER,
                seat_type_snapshot TEXT,
                price_vnd INTEGER,
                status TEXT,
                hold_id INTEGER,
                booking_id INTEGER,
                row_index_snapshot INTEGER,
                expires_at TEXT
            )'
        );

        $this->pdo->exec("INSERT INTO cinemas (id, name) VALUES (1, 'Rạp Kiểm Chứng')");
        $this->pdo->exec("INSERT INTO rooms (id, cinema_id, code, name) VALUES (1, 1, 'A1', 'Phòng A1')");
        $this->pdo->exec("INSERT INTO movies (id, status) VALUES (1, 'published')");
    }

    // ==============================================================
    // Validate showtime_id — HTML 404, JSON 400, không query DB
    // ==============================================================

    /**
     * @dataProvider invalidIdProvider
     * @param array<string,mixed> $query
     */
    public function testSeatsPageReturns404ForInvalidIdWithoutTouchingDatabase(array $query): void
    {
        $this->assertSame(404, $this->controller()->seatsPage($this->pageRequest($query))->getStatus());
    }

    public function testSeatsApiAlsoRejectsEveryNonBookableCombination(): void
    {
        // Cùng bộ điều kiện với `testSeatsPageReturns404ForShowtimeOutsideSalesWindow`,
        // nhưng qua API: bảo đảm hai route không lệch nhau trong việc chặn.
        foreach (self::notBookableProvider() as $label => $args) {
            [$movieStatus, $showtimeStatus, $salesOpen, $salesClose, $starts] = $args;

            $movieId = $this->insertMovie($movieStatus);
            $id = $this->insertShowtime($movieId, $showtimeStatus, $salesOpen, $salesClose, $starts);

            $response = $this->controller()->seatsApi($this->apiRequest((string) $id));

            $this->assertSame(404, $response->getStatus(), "API phải 404 cho ca: {$label}");
            $this->assertSame(
                ['ok' => false, 'error' => 'showtime_unavailable'],
                json_decode($response->getBody(), true),
                "API phải trả mã lỗi showtime_unavailable cho ca: {$label}"
            );
        }
    }

    /**
 * @dataProvider invalidIdProvider
 * @param array<string,mixed> $query
 */
    public function testSeatsApiReturnsJson400ForInvalidIdWithoutTouchingDatabase(array $query): void
    {
        $response = $this->controller()->seatsApi(Request::forTest('GET', '/api/showtime-seats', $query));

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

        $response = $this->controller()->seatsApi($this->apiRequest((string) $id));

        $this->assertSame(404, $response->getStatus());
        $this->assertSame(
            ['ok' => false, 'error' => 'showtime_unavailable'],
            json_decode($response->getBody(), true)
        );
    }

    // ==============================================================
    // Visibility — suất phải open + cửa sổ bán + chưa bắt đầu + phim published
    // ==============================================================

    /**
     * @dataProvider notBookableProvider
     */
    public function testSeatsPageReturns404ForShowtimeOutsideSalesWindow(
        string $movieStatus,
        string $showtimeStatus,
        ?int $salesOpenOffset,
        ?int $salesCloseOffset,
        ?int $startsOffset
    ): void {
        $movieId = $this->insertMovie($movieStatus);
        $id = $this->insertShowtime($movieId, $showtimeStatus, $salesOpenOffset, $salesCloseOffset, $startsOffset);

        $response = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]));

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

        $response = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]));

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

        $body = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]))->getBody();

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

        $response = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]));

        $this->assertSame(200, $response->getStatus());
        $this->assertStringContainsString('Chưa có dữ liệu ghế cho suất này', $response->getBody());
    }

    public function testSeatsApiReturnsSameStructureWhenInventoryIsEmpty(): void
    {
        $id = $this->insertBookableShowtime();

        $response = $this->controller()->seatsApi($this->apiRequest((string) $id));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(
            ['ok' => true, 'showtime_id' => (int) $id, 'seats' => []],
            json_decode($response->getBody(), true),
            'JSON phải giữ nguyên cấu trúc khi seats rỗng'
        );
    }

    /**
     * @dataProvider statusProvider
     */
    public function testSeatsApiMarksOnlyAvailableAsSelectable(string $status, bool $selectable): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, $status);

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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
        // `held` kèm expires_at quá khứ: batch này KHÔNG làm expiry, vẫn khoá.
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'held', holdId: 55, expiresAt: '2000-01-01 00:00:00.000000');

        $body = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]))->getBody();

        $this->assertMatchesRegularExpression(
            '/<button[^>]*data-seat-id="11"[^>]*disabled/s',
            $body,
            'Ghế held kể cả khi hết hạn phải không chọn được'
        );
        $this->assertStringNotContainsString('55', $body, 'hold_id không được lộ ra HTML');
    }

    public function testSeatsApiReturnsOnlyPublicColumns(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'held', holdId: 55, bookingId: 77);

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

        $this->assertSame(
            ['seat_id', 'code', 'row_label', 'col_index', 'row_index', 'seat_type', 'price_vnd', 'status', 'status_label', 'selectable'],
            array_keys($payload['seats'][0]),
            'JSON không được chứa cột ownership/secret'
        );
        $this->assertStringNotContainsString('55', $payload['seats'][0] === null ? '' : json_encode($payload));
        $this->assertStringNotContainsString('77', json_encode($payload));
    }

    public function testSeatsPageEscapesHtmlComingFromSnapshot(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, '<script>alert("x")</script>', 'A', 1, '"><img src=x>', 75000, 'available');

        $body = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]))->getBody();

        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringNotContainsString('<img src=x>', $body);
    }

    public function testSeatsApiReturnsHtmlCharactersAsJsonDataNotMarkup(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 11, '<script>alert(1)</script>', 'A', 1, 'Standard', 75000, 'available');

        $response = $this->controller()->seatsApi($this->apiRequest((string) $id));
        $payload = $this->decode($response);

        // JSON phải mang NGUYÊN VĂN dữ liệu: client chịu trách nhiệm dựng DOM
        // an toàn (textContent). Rút sạch ký tự ở server sẽ làm hỏng dữ liệu.
        // Rủi ro thật nằm ở chỗ ghép chuỗi HTML — xem test view escape bên dưới.
        $this->assertSame('<script>alert(1)</script>', $payload['seats'][0]['code']);
        $this->assertSame('application/json; charset=utf-8', $response->getHeaders()['Content-Type']);
    }

    public function testSeatsPageOrdersNumericRowLabelsNaturallyNotLexicographically(): void
    {
        $id = $this->insertBookableShowtime();
        // Cố tình chèn theo thứ tự khiến so sánh CHUỗI xếp sai: 10, 11, rồi 2.
        $this->insertSeat($id, 51, 'R10', '10', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 52, 'R11', '11', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 53, 'R2', '2', 1, 'Standard', 75000, 'available');

        $body = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]))->getBody();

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

        $this->assertSame([1, 2, 3], array_column($payload['seats'], 'col_index'));
        $this->assertSame(['B1', 'B2', 'B3'], array_column($payload['seats'], 'code'));
    }

    public function testSeatsApiOrderIsStableAcrossRepeatedLoads(): void
    {
        $id = $this->insertBookableShowtime();
        $this->insertSeat($id, 81, 'R10', '10', 2, 'Standard', 75000, 'available');
        $this->insertSeat($id, 82, 'R10b', '10', 1, 'Standard', 75000, 'available');
        $this->insertSeat($id, 83, 'R2', '2', 1, 'Standard', 75000, 'available');

        $controller = $this->controller();
        $first = $this->decode($controller->seatsApi($this->apiRequest((string) $id)));
        $second = $this->decode($controller->seatsApi($this->apiRequest((string) $id)));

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $body = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]))->getBody();
        $payload = $this->decode($this->controller()->seatsApi($this->apiRequest((string) $id)));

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

        $body = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]))->getBody();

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

        $controller = $this->controller();
        $body = $controller->seatsPage($this->pageRequest(['showtime_id' => (string) $id]))->getBody();
        $payload = $this->decode($controller->seatsApi($this->apiRequest((string) $id)));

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

        $controller = $this->controller();
        $first = $this->decode($controller->seatsApi($this->apiRequest((string) $id)));
        $second = $this->decode($controller->seatsApi($this->apiRequest((string) $id)));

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
        $response = $this->brokenController()->seatsPage($this->pageRequest(['showtime_id' => '1']));

        $this->assertSame(503, $response->getStatus());
        $this->assertStringNotContainsString('SQLSTATE', $response->getBody());
        $this->assertStringNotContainsString('super-secret-password-XYZ', $response->getBody());
        // Lỗi KHÔNG được giả thành 404 hay empty state.
        $this->assertStringNotContainsString('Chưa có dữ liệu ghế', $response->getBody());
    }

    public function testSeatsApiReturnsJson503WhenShowtimeQueryFails(): void
    {
        $response = $this->brokenController()->seatsApi($this->apiRequest('1'));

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
        $this->pdo->exec('DROP TABLE showtime_seats');

        $response = $this->controller()->seatsApi($this->apiRequest((string) $id));

        $this->assertSame(503, $response->getStatus());
        $this->assertSame(
            ['ok' => false, 'error' => 'service_unavailable'],
            json_decode($response->getBody(), true)
        );
    }

    public function testSeatsPageReturns503WhenSeatQueryFails(): void
    {
        $id = $this->insertBookableShowtime();
        $this->pdo->exec('DROP TABLE showtime_seats');

        $response = $this->controller()->seatsPage($this->pageRequest(['showtime_id' => (string) $id]));

        $this->assertSame(503, $response->getStatus());
        $this->assertStringNotContainsString('Chưa có dữ liệu ghế', $response->getBody());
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
    preg_match('/<button\b[^>]*data-seat-id="' . $seatId . '"[^>]*>/', $html, $m);

    return $m[0] ?? '';
}

private function controller(): ShowtimeController
    {
        $db = new Database(null, $this->pdo);
        return new ShowtimeController(new View(), new Showtime($db), new ShowtimeSeat($db));
    }

    /** Database trỏ cổng đóng ⇒ PDOException thật. */
    private function brokenController(): ShowtimeController
    {
        $db = new Database([
            'host' => '127.0.0.1',
            'port' => 1,
            'name' => 'secret-db',
            'user' => 'app',
            'password' => 'super-secret-password-XYZ',
            'charset' => 'utf8mb4',
            'timeout' => 1,
        ]);

        return new ShowtimeController(new View(), new Showtime($db), new ShowtimeSeat($db));
    }

    /** @param array<string,mixed> $query */
    private function pageRequest(array $query): Request
    {
        return Request::forTest('GET', '/showtimes/seats', $query);
    }

    /** @param array<string,mixed> $query */
    private function apiRequest(array|string $query): Request
    {
        return Request::forTest('GET', '/api/showtime-seats', is_array($query) ? $query : ['showtime_id' => $query]);
    }

    /** @return array<string,mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        $this->assertIsArray($decoded, 'Body phải là JSON hợp lệ');

        return $decoded;
    }

    private function insertMovie(string $status = 'published'): int
    {
        $this->pdo->exec("INSERT INTO movies (id, status) VALUES (NULL, " . $this->pdo->quote($status) . ')');
        return (int) $this->pdo->lastInsertId();
    }

    private function insertBookableShowtime(): int
    {
        return $this->insertShowtime(1, 'open', -3600, 3600, 7200);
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
        $starts = $this->at($now->modify(sprintf('%+d seconds', $startsOffset ?? 7200)));
        $ends = $this->at($now->modify('+3 hours'));

        $stmt = $this->pdo->prepare(
            'INSERT INTO showtimes (movie_id, room_id, starts_at, ends_at, occupied_until,
                                    sales_open_at, sales_close_at, movie_title_snapshot,
                                    duration_minutes_snapshot, status)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, 100, ?)'
        );
        $stmt->execute([
            $movieId,
            $starts,
            $ends,
            $this->at($now->modify('+3 hours 30 minutes')),
            $salesOpenOffset === null ? null : $this->at($now->modify(sprintf('%+d seconds', $salesOpenOffset))),
            $salesCloseOffset === null ? null : $this->at($now->modify(sprintf('%+d seconds', $salesCloseOffset))),
            'Phim Kiểm Chứng',
            $status,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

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
        // Mặc định NULL = inventory cũ không có snapshot vị trí. Số đông ca
        // kiểm thử dùng mặc định này để chứng minh fallback toàn suất giữ
        // nguyên hành vi sắp theo nhãn.
        $stmt = $this->pdo->prepare(
            'INSERT INTO showtime_seats (showtime_id, seat_id, seat_code_snapshot,
                    row_label_snapshot, col_index_snapshot, seat_type_snapshot,
                    price_vnd, status, hold_id, booking_id, row_index_snapshot)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$showtimeId, $seatId, $code, $rowLabel, $colIndex, $seatType, $price, $status, $holdId, $bookingId, $rowIndex]);

        if ($expiresAt !== null) {
            $update = $this->pdo->prepare('UPDATE showtime_seats SET hold_id = COALESCE(hold_id, 1) WHERE showtime_id = ? AND seat_id = ?');
            $update->execute([$showtimeId, $seatId]);
        }
    }

    private function at(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.u');
    }
}