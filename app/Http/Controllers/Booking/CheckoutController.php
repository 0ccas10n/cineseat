<?php

declare(strict_types=1);

namespace App\Http\Controllers\Booking;

use App\Http\Requests\Public\ShowtimeIdRequest;
use App\Http\Responses\PublicResponses;
use App\Services\Catalog\MoviePresenter;
use App\Services\Catalog\PublicCatalogService;
use App\Services\Payment\PaymentGatewayRegistry;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Response;
use Throwable;

/**
 * Khung trang `/checkout`: chỉ hiển thị tiêu đề suất chiếu. Ghế đang giữ, combo, tóm tắt, đếm ngược,
 * đặt vé và hủy do `public/assets/js/checkout.js` tự tải qua các API (`/api/holds/current`,
 * `/api/showtime-seats`, `/api/concessions`, `/api/bookings*`), nên controller không đọc ghế, hold hay đơn.
 */
final class CheckoutController
{
    public function __construct(
        private readonly PublicCatalogService $catalog,
        private readonly MoviePresenter $moviePresenter
    ) {
    }

    public function show(ShowtimeIdRequest $request): Response
    {
        try {
            // Cấu hình cổng thanh toán sai ⇒ 503 như trước; log chỉ ghi tóm tắt đã che.
            $registry = PaymentGatewayRegistry::fromConfig(
                (array) config('cinema.app.payment'),
                (string) config('cinema.app.app_env', 'development')
            );
            $showtime = $this->catalog->bookableShowtime(
                $request->showtimeId(),
                new DateTimeImmutable('now', new DateTimeZone('UTC'))
            );
        } catch (Throwable $e) {
            return PublicResponses::unavailable('checkout.page', $e);
        }

        if ($showtime === null) {
            return PublicResponses::notFound();
        }

        return PublicResponses::html('booking.checkout', [
            'page_title' => 'Xác nhận đặt vé — CINEVERSE',
            'page_description' => 'Xác nhận ghế, chọn combo và thanh toán.',
            'showtime' => $this->presentShowtime($this->moviePresenter->localizeShowtime($showtime, app()->getLocale())),
            'payment_providers_json' => json_encode($this->translatedProviders($registry), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Nhãn cổng theo ngôn ngữ người xem. Nhãn payOS có hạn mức nên dịch từ mẫu, không dịch chuỗi đã ghép số.
     *
     * @return list<array<string,string>>
     */
    private function translatedProviders(PaymentGatewayRegistry $registry): array
    {
        $locale = app()->getLocale();

        return array_map(static function (array $provider) use ($registry, $locale): array {
            if ($provider['code'] !== 'payos') {
                return array_replace($provider, ['label' => __($provider['label'])]);
            }

            return array_replace($provider, [
                'label' => __(PaymentGatewayRegistry::PAYOS_LABEL, ['amount' => $registry->payosMaxAmountDisplay($locale)]),
                'notice' => __(PaymentGatewayRegistry::PAYOS_NOTICE),
            ]);
        }, $registry->availableProviders());
    }

    /**
     * Gộp sẵn các mảnh hiển thị thành MỘT chuỗi để view không cần điều kiện
     * (`tests/JavaScript/CheckoutPageTest.mjs` đọc view bằng cách thay biểu thức in).
     *
     * @param array<string,mixed> $showtime
     * @return array{id:int,title:string,info_line:string}
     */
    private function presentShowtime(array $showtime): array
    {
        $room = trim((string) ($showtime['room_code'] ?? ''));
        $parts = [
            $this->displayTime((string) ($showtime['starts_at'] ?? '')),
            (string) ($showtime['cinema_name'] ?? ''),
            $room === '' ? '' : __('Phòng :room', ['room' => $room]),
            (string) ($showtime['format'] ?? ''),
            (string) ($showtime['language'] ?? ''),
        ];
        $parts = array_filter($parts, static fn (string $part): bool => $part !== '');

        return [
            'id' => (int) ($showtime['id'] ?? 0),
            'title' => (string) ($showtime['movie_title_snapshot'] ?? ''),
            'info_line' => implode(' · ', $parts),
        ];
    }

    /** `starts_at` trong DB là UTC; parse tường minh dưới UTC rồi mới chuyển sang múi giờ hiển thị. */
    private function displayTime(string $value): string
    {
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'));

        return $parsed === false
            ? ''
            : $parsed->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('H:i d/m/Y');
    }
}
