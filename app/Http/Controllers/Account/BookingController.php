<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Database\OwnedTransaction;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Responses\AdminResponses;
use App\Services\BookingQueries;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Payment\PaymentQueries;
use App\Services\Ticket\BookingTicketReadService;
use App\Services\Ticket\TicketQrRenderer;
use App\Services\Ticket\TicketQueries;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use PDOException;
use UnexpectedValueException;

/** Danh sách đơn và chi tiết vé của tài khoản đã đăng nhập (AccountGate đã kiểm đăng nhập). */
final class BookingController
{
    private const PAGE_SIZE = 10;
    private const MAX_PAGE = 9999;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(Request $request): Response
    {
        $rawPage = $request->query->all()['page'] ?? '1';
        if (!is_string($rawPage) || preg_match('/\A[1-9][0-9]{0,3}\z/D', $rawPage) !== 1) {
            return $this->notFound();
        }

        $page = (int) $rawPage;
        $userId = (int) Auth::id();
        try {
            $rows = OwnedTransaction::read(fn (): array => (new TicketQueries($this->connection))
                ->pageByUser($userId, self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE));
        } catch (PDOException) {
            return AdminResponses::unavailablePage();
        }

        $timezone = $this->displayTimezone();
        $english = app()->getLocale() === 'en';
        $bookings = array_map(static fn (array $row): array => [
            'code' => $row['public_code'],
            // Tên tiếng Anh chỉ để hiển thị; snapshot trong DB giữ nguyên.
            'movieTitle' => ($english && trim((string) ($row['movie_title_en'] ?? '')) !== '')
                ? $row['movie_title_en']
                : $row['movie_title'],
            'startsAtLocal' => BookingTicketReadService::formatLocalTime($row['starts_at'], $timezone),
            'status' => $row['status'],
            'statusLabel' => BookingTicketReadService::BOOKING_STATUS_LABELS[$row['status']],
            'totalText' => BookingTicketReadService::formatVnd((int) $row['total_vnd']),
        ], array_slice($rows, 0, self::PAGE_SIZE));

        return $this->page('account.bookings.index', [
            'page_title' => 'Vé của tôi',
            'bookings' => $bookings,
            'page' => $page,
            'hasNext' => $page < self::MAX_PAGE && count($rows) > self::PAGE_SIZE,
        ]);
    }

    public function show(Request $request): Response
    {
        $code = $request->query->all()['code'] ?? null;
        if (!is_string($code) || preg_match('/\A[0-9a-f]{48}\z/D', $code) !== 1) {
            return $this->notFound();
        }

        $userId = (int) Auth::id();
        try {
            $booking = OwnedTransaction::read(
                fn (): ?array => (new BookingQueries($this->connection))->findByCode($code)
            );
            // Đơn của người khác, đơn khách và mã không tồn tại cho cùng một phản hồi.
            if ($booking === null || $booking['user_id'] === null || (int) $booking['user_id'] !== $userId) {
                return $this->notFound();
            }

            // Khóa giải mã chỉ được dựng sau khi đơn đã qua kiểm quyền.
            $reader = new BookingTicketReadService(
                $this->connection,
                TokenVault::fromKeySpec((string) config('cinema.app.app_keys')),
                new TicketQrRenderer(),
                $this->displayTimezone()
            );
            $details = $reader->forBooking($booking);
            $details['resumeUrl'] = $this->resumeUrl($booking);
        } catch (PDOException | TokenVaultException | UnexpectedValueException) {
            return AdminResponses::unavailablePage();
        }

        // Trang mang mã QR (view khai `local_scripts_only`).
        return $this->page('account.bookings.show', [
            'page_title' => 'Chi tiết đơn đặt vé',
            'booking' => $details,
        ])->header('Content-Security-Policy', SecurityHeaders::contentSecurityPolicy(true));
    }

    /**
     * Đích của nút "Tiếp tục thanh toán": đơn đã có lượt thanh toán đang xử lý thì về trang chờ của lượt đó (QR
     * payOS), chưa có thì về checkout để chọn cổng. Mã đơn ở checkout đi trong fragment để không vào log server.
     *
     * @param array<string,mixed> $booking
     */
    private function resumeUrl(array $booking): ?string
    {
        if ($booking['status'] !== 'pending_payment') {
            return null;
        }
        $code = (string) $booking['public_code'];
        $active = OwnedTransaction::read(fn (): ?array => (new PaymentQueries($this->connection))->activeSnapshot($code));
        if ($active !== null) {
            return '/payments/return?' . http_build_query(['provider' => $active['provider'], 'code' => $code]);
        }

        return '/checkout?showtime_id=' . (int) $booking['showtime_id'] . '#booking=' . $code;
    }

    private function displayTimezone(): string
    {
        return (string) config('cinema.app.timezone', 'UTC');
    }

    /** @param array<string,mixed> $data */
    private function page(string $view, array $data): Response
    {
        return AdminResponses::page($view, $data)->header('Referrer-Policy', 'no-referrer');
    }

    private function notFound(): Response
    {
        return AdminResponses::page('errors.not-found-page', ['page_title' => '404 — Không tìm thấy trang'], 404);
    }
}
