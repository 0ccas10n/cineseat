<?php

declare(strict_types=1);

namespace App\Http\Controllers\Booking;

use App\Database\OwnedTransaction;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Requests\Admin\FormBody;
use App\Http\Responses\AdminResponses;
use App\Http\Responses\PublicResponses;
use App\Services\BookingQueries;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Ticket\BookingTicketReadService;
use App\Services\Ticket\TicketQrRenderer;
use App\Services\Ticket\TicketQueries;
use App\Services\VisitorService;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PDOException;
use UnexpectedValueException;

/** Trang xem đơn của khách (cấp CSRF) và API đọc đơn theo quyền của token trong body. */
final class GuestBookingController
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function page(Request $request, VisitorService $visitors): Response
    {
        try {
            // Trang cần visitor để POST kèm token CSRF được VisitorApiGate nhận.
            $visitors->ensure();
        } catch (PDOException $failure) {
            // Visitor đi qua Eloquent: log ghi tên lỗi driver, không ghi lớp bọc.
            error_log('[bookings.view] unavailable: ' . OwnedTransaction::driverError($failure)::class);

            return AdminResponses::unavailablePage()->header('Referrer-Policy', 'no-referrer');
        }

        return PublicResponses::html('booking.view', [
            'page_title' => 'Chi tiết đơn đặt vé — Cinema Booking',
            'csrf_token' => $request->session()->token(),
            'csrf_header' => 'X-CSRF-Token',
            'view_api' => '/api/bookings/view',
        ])->withHeaders(self::PRIVATE_HEADERS + [
            // Trang đọc token từ fragment (view khai `local_scripts_only`).
            'Content-Security-Policy' => SecurityHeaders::contentSecurityPolicy(true),
        ]);
    }

    public function view(Request $request): Response
    {
        // shortcut: chưa rate limit POST /api/bookings/view (token 256 bit + CSRF), thêm khi có dấu hiệu dò token.
        $token = FormBody::of($request)['token'] ?? null;
        if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token) !== 1) {
            return $this->notFound();
        }

        try {
            $booking = OwnedTransaction::read(function () use ($token): ?array {
                $bookingId = (new TicketQueries($this->connection))
                    ->activeBookingIdByTokenHash(TokenVault::hashToken($token));

                return $bookingId === null ? null : (new BookingQueries($this->connection))->find($bookingId);
            });
            if ($booking === null) {
                return $this->notFound();
            }

            // Khóa giải mã chỉ được dựng sau khi token đã được chấp nhận.
            $reader = new BookingTicketReadService(
                $this->connection,
                TokenVault::fromKeySpec((string) config('cinema.app.app_keys')),
                new TicketQrRenderer(),
                (string) config('cinema.app.timezone', 'UTC')
            );

            return $this->json(200, ['ok' => true, 'booking' => $reader->forBooking($booking)]);
        } catch (TokenVaultException | UnexpectedValueException | PDOException $failure) {
            error_log('[bookings.view] unavailable: ' . $failure::class);

            return $this->json(503, ['ok' => false, 'error' => 'service_unavailable']);
        }
    }

    private function notFound(): Response
    {
        return $this->json(404, ['ok' => false, 'error' => 'booking_not_found']);
    }

    /** @param array<string,mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        return PublicResponses::json($payload, $status, JSON_UNESCAPED_UNICODE)->withHeaders(self::PRIVATE_HEADERS);
    }
}
