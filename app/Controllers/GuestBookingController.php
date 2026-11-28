<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Database\OwnedTransaction;
use App\Services\BookingQueries;
use App\Services\Crypto\TokenVault;
use App\Services\Crypto\TokenVaultException;
use App\Services\Ticket\BookingTicketReadService;
use App\Services\Ticket\TicketQueries;
use Closure;
use PDOException;
use UnexpectedValueException;

/** Cấp CSRF cho trang khách và đọc đơn theo quyền của token trong body. */
final class GuestBookingController
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];

    /** @param Closure(): BookingTicketReadService $readServiceFactory */
    public function __construct(
        private readonly AppContext $context,
        private readonly View $view,
        private readonly BookingQueries $bookings,
        private readonly TicketQueries $tickets,
        private readonly Closure $readServiceFactory
    ) {
    }

    public function page(Request $request): Response
    {
        try {
            $session = $this->context->currentSessionRow() ?? $this->context->createGuestSession($request);
            $csrfToken = $this->context->csrf->getOrCreateToken((int) $session['id']);
        } catch (PDOException $failure) {
            error_log('[bookings.view] unavailable: ' . $failure::class);
            return $this->unavailablePage();
        }

        $html = $this->view->setLayout('main')->render('booking/view', [
            'page_title' => 'Chi tiết đơn đặt vé — Cinema Booking',
            'csrf_token' => $csrfToken,
            'csrf_header' => $this->context->csrf->headerName(),
            'view_api' => '/api/bookings/view',
        ]);
        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'] + self::PRIVATE_HEADERS, $html);
    }

    public function unavailablePage(): Response
    {
        $html = $this->view->setLayout('')->render('health/unavailable', [
            'page_title' => '503 — Service Unavailable',
        ]);
        return new Response(503, ['Content-Type' => 'text/html; charset=utf-8'] + self::PRIVATE_HEADERS, $html);
    }

    public function view(Request $request): Response
    {
        // shortcut: chưa rate limit POST /api/bookings/view (token 256 bit + CSRF), thêm khi có dấu hiệu dò token.
        $token = $request->getPost('token');
        if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token) !== 1) {
            return $this->notFound();
        }

        try {
            $booking = OwnedTransaction::read(function () use ($token): ?array {
                $bookingId = $this->tickets->activeBookingIdByTokenHash(TokenVault::hashToken($token));

                return $bookingId === null ? null : $this->bookings->find($bookingId);
            });
            if ($booking === null) {
                return $this->notFound();
            }

            $reader = ($this->readServiceFactory)();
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
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'] + self::PRIVATE_HEADERS,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
    }
}
