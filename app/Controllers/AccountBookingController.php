<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Database\OwnedTransaction;
use App\Services\BookingQueries;
use App\Services\Crypto\TokenVaultException;
use App\Services\Ticket\BookingTicketReadService;
use App\Services\Ticket\TicketQueries;
use Closure;
use PDOException;
use UnexpectedValueException;

/** Đọc danh sách đơn và chi tiết vé của tài khoản đã đăng nhập. */
final class AccountBookingController
{
    private const PAGE_SIZE = 10;
    private const MAX_PAGE = 9999;

    /** @param Closure(): BookingTicketReadService $readServiceFactory */
    public function __construct(
        private readonly AppContext $context,
        private readonly View $view,
        private readonly BookingQueries $bookings,
        private readonly TicketQueries $tickets,
        private readonly Closure $readServiceFactory
    ) {
    }

    public function index(Request $request, string $displayTimezone): Response
    {
        $rawPage = $request->getQuery('page', '1');
        if (!is_string($rawPage) || preg_match('/\A[1-9][0-9]{0,3}\z/D', $rawPage) !== 1) {
            return $this->notFound();
        }

        $page = (int) $rawPage;
        $userId = (int) $this->context->currentSessionRow()['user_id'];
        try {
            $rows = OwnedTransaction::read(
                fn (): array => $this->tickets->pageByUser($userId, self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE)
            );
        } catch (PDOException) {
            return $this->unavailable();
        }

        $bookings = array_map(static fn (array $row): array => [
            'code' => $row['public_code'],
            'movieTitle' => $row['movie_title'],
            'startsAtLocal' => BookingTicketReadService::formatLocalTime($row['starts_at'], $displayTimezone),
            'statusLabel' => BookingTicketReadService::BOOKING_STATUS_LABELS[$row['status']],
            'totalText' => BookingTicketReadService::formatVnd((int) $row['total_vnd']),
        ], array_slice($rows, 0, self::PAGE_SIZE));

        return $this->html(200, 'account/bookings/index', [
            'page_title' => 'Vé của tôi',
            'bookings' => $bookings,
            'page' => $page,
            'hasNext' => $page < self::MAX_PAGE && count($rows) > self::PAGE_SIZE,
        ]);
    }

    public function show(Request $request): Response
    {
        $code = $request->getQuery('code');
        if (!is_string($code) || preg_match('/\A[0-9a-f]{48}\z/D', $code) !== 1) {
            return $this->notFound();
        }

        $userId = (int) $this->context->currentSessionRow()['user_id'];
        try {
            $booking = OwnedTransaction::read(fn (): ?array => $this->bookings->findByCode($code));
            if ($booking === null || $booking['user_id'] === null || (int) $booking['user_id'] !== $userId) {
                return $this->notFound();
            }

            $readService = ($this->readServiceFactory)();
            $details = $readService->forBooking($booking);
        } catch (PDOException | TokenVaultException | UnexpectedValueException) {
            return $this->unavailable();
        }

        return $this->html(200, 'account/bookings/show', [
            'page_title' => 'Chi tiết đơn đặt vé',
            'booking' => $details,
        ]);
    }

    public function notFound(): Response
    {
        return $this->html(404, 'errors/404', ['page_title' => '404 — Không tìm thấy trang']);
    }

    public function unavailable(): Response
    {
        return $this->html(503, 'health/unavailable', ['page_title' => '503 — Service Unavailable']);
    }

    /** @param array<string,mixed> $data */
    private function html(int $status, string $template, array $data): Response
    {
        $headers = ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'];
        if ($status === 200) {
            $headers['Referrer-Policy'] = 'no-referrer';
        }

        $body = $this->view->setLayout($status === 503 ? '' : 'main')->render($template, $data);
        return new Response($status, $headers, $body);
    }
}
