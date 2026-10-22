<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\Showtime;
use App\Models\ShowtimeSeat;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * ShowtimeController — sơ đồ ghế của một suất (Task 4.3 phần consumer).
 *
 * Phạm vi: CHỈ ĐỌC + chọn ghế cục bộ ở trình duyệt. KHÔNG giữ ghế thật:
 * không session/cookie, không POST, không `hold_id`, không countdown, không
 * booking. Tiêu chí bước 4 của `integration-plan.md` về `ShowtimePublisher` /
 * tạo inventory CHƯA đóng.
 *
 * Hai route exact-match (không sửa Router):
 * - `GET /showtimes/seats?showtime_id=N`      → HTML khung trang + sơ đồ
 * - `GET /api/showtime-seats?showtime_id=N`  → JSON trạng thái ghế (AJAX)
 *
 * Thứ tự kiểm tra cố ý: validate id → tra suất → tra ghế. Id sai bị loại
 * TRƯỚC khi query (request đoán id không tạo tải truy vấn nào), và lỗi DB
 * vẫn là 503 chứ không bị đổi thành 404 (không che sự cố dưới dạng
 * "không tìm thấy").
 *
 * Phân biệt HTML vs JSON: input sai là 404 ở HTML nhưng JSON 400 ở API —
 * vì API là hợp đồng cho máy, 404 là "suất không bán được" còn 400 là
 * "yêu cầu sai" và JS cần phân biệt để báo lỗi khác với suất hết hạn.
 */
final class ShowtimeController
{
    /** Cột `showtimes.id` là BIGINT UNSIGNED; chặn tràn khi ép về PHP int. */
    private const MAX_ID = 9223372036854775807;

    /** Trạng thái ghế người dùng được chọn. Chỉ `available`. */
    private const SELECTABLE_STATUS = 'available';

    /** Nhãn tiếng Việt hiển thị cho từng status (không đoán ownership). */
    private const STATUS_LABELS = [
        'available'     => 'Trống',
        'held'          => 'Tạm bận',
        'pending_payment' => 'Chờ thanh toán',
        'sold'          => 'Đã bán',
        'blocked'       => 'Bị chặn',
    ];

    public function __construct(
        private readonly View $view,
        private readonly Showtime $showtimes,
        private readonly ShowtimeSeat $seats
    ) {
    }

    // ==============================================================
    // HTML — GET /showtimes/seats?showtime_id=N
    // ==============================================================

    /**
     * Trang sơ đồ ghế. Input sai → 404 (khác JSON, xem `seatsApi()`).
     */
    public function seatsPage(Request $request): Response
    {
        $showtimeId = $this->parseShowtimeId($request);
        if ($showtimeId === null) {
            return Response::notFound($this->renderNotFound());
        }

        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $showtime = $this->showtimes->findBookableById($showtimeId, $asOf);
        } catch (PDOException $e) {
            error_log('[showtime.seats] DB failure: ' . $e->getMessage());
            return Response::serviceUnavailable($this->renderUnavailable());
        } catch (Throwable $e) {
            error_log('[showtime.seats] unexpected failure: ' . $e->getMessage());
            return Response::serviceUnavailable($this->renderUnavailable());
        }

        if ($showtime === null) {
            return Response::notFound($this->renderNotFound());
        }

        try {
            $seatRows = $this->seats->findByShowtime($showtimeId);
        } catch (PDOException $e) {
            error_log('[showtime.seats] DB failure: ' . $e->getMessage());
            return Response::serviceUnavailable($this->renderUnavailable());
        } catch (Throwable $e) {
            error_log('[showtime.seats] unexpected failure: ' . $e->getMessage());
            return Response::serviceUnavailable($this->renderUnavailable());
        }

        $html = $this->view->setLayout('main')->render('showtimes/seats', [
            'page_title' => $this->pageTitle($showtime),
            'page_description' => 'Chọn ghế cho suất chiếu tại Cinema Booking.',
            'showtime' => $this->prepareShowtime($showtime),
            // Nạp sẵn danh sách ghế để trang có nội dung ngay, JS chỉ tải lại
            // trạng thái khi bấm nút. Cùng một hàm chuẩn hoá với API ⇒ HTML và
            // JSON không lệch nhau.
            'seat_groups' => $this->groupSeats($seatRows),
        ]);

        return Response::ok($html);
    }

    // ==============================================================
    // JSON — GET /api/showtime-seats?showtime_id=N
    // ==============================================================

    /**
     * Trạng thái ghế cho AJAX. Cấu trúc JSON nhất quán kể cả khi
     * `seats = []` ⇒ client phân biệt được "chưa có dữ liệu ghế" với lỗi.
     *
     * - input sai           → 400
     * - suất không bán được → 404
     * - lỗi DB             → 503
     */
    public function seatsApi(Request $request): Response
    {
        $showtimeId = $this->parseShowtimeId($request);
        if ($showtimeId === null) {
            return $this->jsonError(400, 'invalid_request');
        }

        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $showtime = $this->showtimes->findBookableById($showtimeId, $asOf);
        } catch (PDOException $e) {
            error_log('[showtime.seats.api] DB failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[showtime.seats.api] unexpected failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        }

        if ($showtime === null) {
            return $this->jsonError(404, 'showtime_unavailable');
        }

        try {
            $seatRows = $this->seats->findByShowtime($showtimeId);
        } catch (PDOException $e) {
            error_log('[showtime.seats.api] DB failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        } catch (Throwable $e) {
            error_log('[showtime.seats.api] unexpected failure: ' . $e->getMessage());
            return $this->jsonError(503, 'service_unavailable');
        }

        $payload = [
            'ok' => true,
            'showtime_id' => (int) $showtime['id'],
            // Sắp lại bằng CÙNG bộ quy tắc của `groupSeats()` để JSON và HTML
            // cùng thứ tự hàng/cột (JS dựng lại lưới từ payload này).
            'seats' => $this->sortedSeats($seatRows),
        ];

        return $this->json(200, $payload);
    }

    /**
     * Ghế đã chuẩn hoá + sắp theo hàng tự nhiên, cột, `seat_id`.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function sortedSeats(array $rows): array
    {
        $sorted = $rows;
        usort($sorted, [self::class, 'compareSeatPosition']);

        return array_map([$this, 'prepareSeat'], $sorted);
    }

    // ==============================================================
    // Validate id
    // ==============================================================

    /**
     * Chỉ nhận `showtime_id` là chuỗi số nguyên dương trong đúng miền int64.
     *
     * Chặn TRƯỚC khi ép kiểu (ép `1e3`, `1.5`, `12abc`, mảng hay giá trị vượt
     * `PHP_INT_MAX` sang int sẽ ra số khác — ví dụ `(int) '1e3' = 1000`,
     * `(int) '9223372036854775808' = PHP_INT_MAX` — tức vẫn truy được một suất
     * khác với cái người dùng gõ).
     */
    private function parseShowtimeId(Request $request): ?int
    {
        $raw = $request->getQuery('showtime_id');
        if (!is_string($raw) || preg_match('/^[1-9][0-9]{0,18}$/', $raw) !== 1) {
            return null;
        }

        $value = (int) $raw;
        return ($value >= 1 && $value <= self::MAX_ID) ? $value : null;
    }

    // ==============================================================
    // Chuẩn hoá dữ liệu
    // ==============================================================

    /**
     * Gom ghế theo hàng, hàng xếp theo THỨ TỰ TỰ NHIÊN của nhãn.
     *
     * Vì sao không để SQL lo: `ORDER BY row_label_snapshot` là so sánh CHUỖI,
     * nên `10` đứng trước `11` và trước `2`. Người dùng thấy hàng `2` bị đẩy
     * xuống dưới hàng `10`. Sửa ở consumer bằng `strnatcasecmp` — KHÔNG cần
     * migration, KHÔNG cần JOIN bảng layout hiện tại.
     *
     * Tie-break xác định (cùng nhãn hoặc nhãn chữ/số trùng khi so tự nhiên):
     * `col_index` rồi `seat_id`. Nhờ vậy thứ tự lặp lại cho **cùng một** dữ
     * liệu ở HTML lẫn JSON, và qua nhiều lần tải lại vẫn y hệt.
     *
     * GIỚI HẠN CÒN LẠI (không nâng được trong consumer): `showtime_seats` không
     * lưu `row_index_snapshot`, nên không thể tái dựng **vị trí hàng vật lý**
     * (ví dụ hàng `2` có thể nằm sau hành lang nào đó) — chỉ thứ tự hiển thị
     * là xác định được từ nhãn. Việc này cần migration cột `row_index_snapshot`;
     * KHÔNG suy đoán giá trị thay thế và KHÔNG dựng hàng trống.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{row_label:string,seats:list<array<string,mixed>>}>
     */
    private function groupSeats(array $rows): array
    {
        $sorted = $rows;
        usort($sorted, [self::class, 'compareSeatPosition']);

        $groups = [];
        foreach ($sorted as $row) {
            $label = (string) ($row['row_label_snapshot'] ?? '');
            $groups[$label]['row_label'] = $label;
            $groups[$label]['seats'][] = $this->prepareSeat($row);
        }

        return array_values($groups);
    }

    /**
     * So sánh vị trí ghế: hàng tự nhiên → cột → `seat_id`.
     *
     * Hàm tĩnh (không dùng `$this`) để truyền trực tiếp cho `usort()`.
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private static function compareSeatPosition(array $a, array $b): int
    {
        $labelA = (string) ($a['row_label_snapshot'] ?? '');
        $labelB = (string) ($b['row_label_snapshot'] ?? '');

        // `strnatcasecmp` cho `2` < `10` < `11`; so sánh chuỗi thuần sẽ phá vỡ khi
        // nhãn chỉ khác hoa/thường (`A` vs `a`) mà tự nhiên coi là bằng.
        $byLabel = strnatcasecmp($labelA, $labelB) ?: strcmp($labelA, $labelB);

        return $byLabel
            ?: ((int) ($a['col_index_snapshot'] ?? 0) <=> (int) ($b['col_index_snapshot'] ?? 0))
            ?: ((int) ($a['seat_id'] ?? 0) <=> (int) ($b['seat_id'] ?? 0));
    }

    /**
     * Một ghế đã ép về kiểu đã biết + nhãn trạng thái bằng chữ.
     *
     * KHÔNG đưa `hold_id`/`booking_id` ra ngoài: client không được biết ghế
     * đang thuộc về ai. `seat_id` là số nguyên để JS so khớp, không phải bí mật.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function prepareSeat(array $row): array
    {
        $status = (string) ($row['status'] ?? '');

        return [
            'seat_id' => (int) ($row['seat_id'] ?? 0),
            'code' => (string) ($row['seat_code_snapshot'] ?? ''),
            'row_label' => (string) ($row['row_label_snapshot'] ?? ''),
            'col_index' => (int) ($row['col_index_snapshot'] ?? 0),
            'seat_type' => (string) ($row['seat_type_snapshot'] ?? ''),
            'price_vnd' => (int) ($row['price_vnd'] ?? 0),
            'status' => $status,
            'status_label' => self::STATUS_LABELS[$status] ?? 'Không rõ',
            'selectable' => ($status === self::SELECTABLE_STATUS),
        ];
    }

    /**
     * @param array<string,mixed> $showtime
     * @return array<string,mixed>
     */
    private function prepareShowtime(array $showtime): array
    {
        return [
            'id' => (int) ($showtime['id'] ?? 0),
            'title' => (string) ($showtime['movie_title_snapshot'] ?? ''),
            'starts_at_display' => $this->displayTime((string) ($showtime['starts_at'] ?? '')),
            'duration_minutes' => (int) ($showtime['duration_minutes_snapshot'] ?? 0),
            'cinema_name' => (string) ($showtime['cinema_name'] ?? ''),
            'room_code' => (string) ($showtime['room_code'] ?? ''),
            'format' => (string) ($showtime['format'] ?? ''),
            'language' => (string) ($showtime['language'] ?? ''),
        ];
    }

    /**
     * `starts_at` trong DB là UTC; parse tường minh dưới UTC rồi mới chuyển sang
     * timezone hiển thị (không để PHP tự đoán múi giờ chuỗi nào).
     */
    private function displayTime(string $value): string
    {
        $parsed = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u',
            $value,
            new DateTimeZone('UTC')
        );

        return ($parsed === false)
            ? ''
            : $parsed->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('H:i d/m/Y');
    }

    /** @param array<string,mixed> $showtime */
    private function pageTitle(array $showtime): string
    {
        $title = trim((string) ($showtime['movie_title_snapshot'] ?? ''));

        return ($title === '') ? 'Chọn ghế — Cinema Booking' : "Chọn ghế — {$title}";
    }

    // ==============================================================
    // Response phụ
    // ==============================================================

    /**
     * `Response::ok()` chỉ có sẵn; JSON đặt header thủ công, không thêm helper
     * mới vào Core.
     *
     * @param array<string,mixed> $payload
     */
    private function json(int $status, array $payload): Response
    {
        $body = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], $body);
    }

    /**
     * Lỗi JSON. `error` là mã ngắn để JS quyết định thông báo — KHÔNG kèm
     * chi tiết DB/exception.
     */
    private function jsonError(int $status, string $code): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $code]);
    }

    private function renderNotFound(): string
    {
        $this->view->setLayout('');
        return $this->view->render('errors/404', [
            'page_title' => '404 — Không tìm thấy trang',
        ]);
    }

    private function renderUnavailable(): string
    {
        $this->view->setLayout('');
        return $this->view->render('health/unavailable', [
            'page_title' => '503 — Service Unavailable',
        ]);
    }
}