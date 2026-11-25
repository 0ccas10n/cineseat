<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Legacy\Models\Showtime;
use App\Services\Payment\PaymentGatewayRegistry;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * CheckoutController — khung trang `/checkout` (Task 8.3, M1c).
 *
 * Trang CHỈ hiển thị tiêu đề suất chiếu (đọc `Showtime::findBookableById`, model
 * đã có từ Task 4.3). Ghế đang giữ, combo, tóm tắt, đếm ngược, đặt vé/hủy đều do
 * `public/assets/js/checkout.js` tự tải qua các API đã có (`/api/holds/current`,
 * `/api/showtime-seats`, `/api/concessions`, `/api/bookings*`) — Controller
 * KHÔNG đọc `ShowtimeSeat`/`SeatHold`/`Booking`.
 *
 * Validate id và phân loại lỗi (404 input sai/suất không bán được, 503 lỗi DB)
 * giống hệt `ShowtimeController::seatsPage()` — cùng khuôn, cùng hằng số.
 */
final class CheckoutController
{
    /** Cột `showtimes.id` là BIGINT UNSIGNED; chặn tràn khi ép về PHP int. */
    private const MAX_ID = 9223372036854775807;

    public function __construct(
        private readonly View $view,
        private readonly Showtime $showtimes,
        private readonly PaymentGatewayRegistry $paymentRegistry
    ) {
    }

    public function index(Request $request): Response
    {
        $showtimeId = $this->parseShowtimeId($request);
        if ($showtimeId === null) {
            return Response::notFound($this->renderNotFound());
        }

        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $showtime = $this->showtimes->findBookableById($showtimeId, $asOf);
        } catch (PDOException $e) {
            error_log('[checkout.page] DB failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        } catch (Throwable $e) {
            error_log('[checkout.page] unexpected failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable($this->renderUnavailable());
        }

        if ($showtime === null) {
            return Response::notFound($this->renderNotFound());
        }

        $html = $this->view->setLayout('main')->render('booking/checkout', [
            'page_title' => 'Xác nhận đặt vé — Cinema Booking',
            'page_description' => 'Xác nhận ghế, chọn combo và thanh toán.',
            'showtime' => $this->prepareShowtime($showtime),
            'payment_providers_json' => json_encode($this->paymentRegistry->availableProviders(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);

        return Response::ok($html);
    }

    /**
     * Chỉ nhận `showtime_id` là chuỗi số nguyên dương trong đúng miền int64,
     * kiểm TRƯỚC khi ép kiểu (khuôn `ShowtimeController::parseShowtimeId`).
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

    /**
     * Gộp sẵn các mảnh hiển thị thành MỘT chuỗi để view không cần `<?php if ?>`
     * (`tests/JavaScript/CheckoutPageTest.mjs` đọc view bằng regex thay thế
     * `<?= $this->escape($x) ?>`, không xử lý được điều kiện PHP).
     *
     * @param array<string,mixed> $showtime
     * @return array{id:int,title:string,info_line:string}
     */
    private function prepareShowtime(array $showtime): array
    {
        $parts = [
            $this->displayTime((string) ($showtime['starts_at'] ?? '')),
            (string) ($showtime['cinema_name'] ?? ''),
            trim('Phòng ' . (string) ($showtime['room_code'] ?? '')),
            (string) ($showtime['format'] ?? ''),
            (string) ($showtime['language'] ?? ''),
        ];

        $parts = array_filter($parts, static fn (string $part): bool => $part !== '' && $part !== 'Phòng');

        return [
            'id' => (int) ($showtime['id'] ?? 0),
            'title' => (string) ($showtime['movie_title_snapshot'] ?? ''),
            'info_line' => implode(' · ', $parts),
        ];
    }

    /**
     * `starts_at` trong DB là UTC; parse tường minh dưới UTC rồi mới chuyển sang
     * timezone hiển thị (khuôn `ShowtimeController::displayTime`).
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
