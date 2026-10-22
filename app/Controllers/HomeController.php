<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\Movie;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * HomeController — xử lý route trang chủ và trang lỗi.
 *
 * Task 4.1 — trang chủ hiển thị danh sách phim đang chiếu:
 * - Controller gọi `Movie::findNowShowing()`; SQL nằm trong Model, KHÔNG có
 *   query trong controller hay trong view.
 * - Mốc thời gian UTC được tạo MỘT LẦN cho request rồi truyền vào Model
 *   (Model không tự đọc đồng hồ).
 * - Lỗi DB đi theo đúng cơ chế xử lý lỗi hiện có (giống HealthController):
 *   log nội bộ + Response 503 với trang lỗi tối giểu; KHÔNG nuốt lỗi rồi
 *   hiển thị như danh sách rỗng.
 */
final class HomeController
{
    public function __construct(
        private readonly View $view,
        private readonly Movie $movies
    ) {
    }

    public function index(Request $request): Response
    {
        // Một thời điểm UTC duy nhất cho request này.
        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $rows = $this->movies->findNowShowing($asOf);
        } catch (PDOException $e) {
            error_log('[home] DB failure: ' . $e->getMessage());
            return Response::serviceUnavailable($this->renderUnavailable());
        } catch (Throwable $e) {
            error_log('[home] unexpected failure: ' . $e->getMessage());
            return Response::serviceUnavailable($this->renderUnavailable());
        }

        $html = $this->view->setLayout('main')->render('home/index', [
            'page_title' => 'Cinema Booking',
            'page_description' => 'Đặt vé xem phim online — nhanh chóng và dễ dàng.',
            'movies' => array_map([$this, 'prepareMovie'], $rows),
        ]);

        return Response::ok($html);
    }

    public function notFound(Request $request): string
    {
        $this->view->setLayout('');
        return $this->view->render('errors/404', [
            'page_title' => '404 — Không tìm thấy trang',
        ]);
    }

    public function methodNotAllowed(Request $request, array $allowed): string
    {
        $this->view->setLayout('');
        return $this->view->render('errors/405', [
            'page_title' => '405 — Phương thức không được phép',
            'method' => $request->getMethod(),
            'path' => $request->getPath(),
            'allow' => $allowed,
        ]);
    }

    /**
     * Chuẩn hoá 1 dòng phim thành dữ liệu để view hiển thị.
     *
     * Chỉ giữ những gì card hiển thị: tên phim, thời lượng, phân loại tuổi
     * (khi có) và poster đã kiểm tra an toàn. KHÔNG hiển thị giá / còn ghế —
     * query hiện tại không kiểm chứng hai thứ đó.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function prepareMovie(array $row): array
    {
        $ageRating = $row['age_rating'] ?? null;
        $ageRating = ($ageRating === null) ? null : trim((string) $ageRating);

        return [
            'title' => (string) ($row['title'] ?? ''),
            'duration_minutes' => (int) ($row['duration_minutes'] ?? 0),
            'age_rating' => ($ageRating === '') ? null : $ageRating,
            'poster_url' => $this->safePosterUrl($row['poster_path'] ?? null),
        ];
    }

    /**
     * Chỉ nhận nguồn poster an toàn: đường dẫn nội bộ tuyệt đối (bắt đầu bằng
     * `/` nhưng KHÔNG phải `//`) hoặc URL `https`. Mọi scheme khác — kể cả
     * `javascript:` hay `data:` — bị loại. Trả null để view dùng phần thay thế.
     */
    private function safePosterUrl(mixed $posterPath): ?string
    {
        if (!is_string($posterPath)) {
            return null;
        }

        $value = trim($posterPath);
        if ($value === '') {
            return null;
        }

        // Ký tự điều khiển / backslash có thể phá vỡ thuộc tính HTML. Backslash
        // cũng bị loại vì trình duyệt quy về '/' → "/\evil.com" thành "//evil.com"
        // (protocol-relative) → gọi ra ngoài.
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $value) === 1) {
            return null;
        }

        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return $value;
        }

        if (preg_match('#^https://[^\s"\'<>\\\\]+$#i', $value) === 1) {
            return $value;
        }

        return null;
    }

    /**
     * Trang 503 dùng chung — tái dùng view lỗi sẵn có thay vì nhân bản.
     */
    private function renderUnavailable(): string
    {
        $this->view->setLayout('');
        return $this->view->render('health/unavailable', [
            'page_title' => '503 — Service Unavailable',
        ]);
    }
}
