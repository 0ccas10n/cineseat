<?php

// Trang sơ đồ ghế và API trạng thái ghế của một suất.

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Requests\Public\ShowtimeIdRequest;
use App\Http\Responses\PublicResponses;
use App\Services\Catalog\MoviePresenter;
use App\Services\Catalog\PublicCatalogService;
use App\Services\Catalog\SeatMapPresenter;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Response;
use Throwable;

/**
 * Chỉ đọc. Thứ tự: kiểm id (FormRequest), tra suất, tra ghế. `try` chỉ bọc truy vấn để lỗi DB
 * là 503, không bị đổi thành 404. HTML và JSON dùng chung một bộ chuẩn hoá nên không lệch nhau.
 */
final class ShowtimeSeatController
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(
        private readonly PublicCatalogService $catalog,
        private readonly SeatMapPresenter $presenter,
        private readonly MoviePresenter $moviePresenter
    ) {
    }

    public function page(ShowtimeIdRequest $request): Response
    {
        $showtimeId = $request->showtimeId();
        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $showtime = $this->catalog->bookableShowtime($showtimeId, $asOf);
            $rows = $showtime === null ? [] : $this->catalog->showtimeSeats($showtimeId);
        } catch (Throwable $e) {
            return PublicResponses::unavailable('showtime.seats', $e);
        }

        if ($showtime === null) {
            return PublicResponses::notFound();
        }

        $rows = $this->presenter->withEffectiveStatus($rows, $asOf);
        $showtime = $this->moviePresenter->localizeShowtime($showtime, app()->getLocale());

        return PublicResponses::html('showtimes.seats', [
            'page_title' => $this->presenter->pageTitle($showtime, __('Chọn ghế')),
            'page_description' => 'Chọn ghế cho suất chiếu tại CINEVERSE.',
            'showtime' => $this->presenter->showtime($showtime),
            // Nạp sẵn ghế để trang có nội dung ngay; JS chỉ cập nhật trạng thái khi tải lại.
            'seat_groups' => $this->presenter->groups($rows, $this->presenter->useSnapshotRowIndex($rows)),
        ]);
    }

    /** `seats: []` vẫn đúng cấu trúc để client phân biệt "chưa có ghế" với lỗi. */
    public function api(ShowtimeIdRequest $request): Response
    {
        $showtimeId = $request->showtimeId();
        $asOf = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $showtime = $this->catalog->bookableShowtime($showtimeId, $asOf);
            $rows = $showtime === null ? [] : $this->catalog->showtimeSeats($showtimeId);
        } catch (Throwable $e) {
            PublicResponses::log('showtime.seats.api', $e);

            return PublicResponses::jsonError(503, 'service_unavailable');
        }

        if ($showtime === null) {
            return PublicResponses::jsonError(404, 'showtime_unavailable');
        }

        $rows = $this->presenter->withEffectiveStatus($rows, $asOf);

        return PublicResponses::json([
            'ok' => true,
            'showtime_id' => (int) $showtime['id'],
            'seats' => $this->presenter->sorted($rows, $this->presenter->useSnapshotRowIndex($rows)),
        ], 200, self::JSON_FLAGS);
    }
}
