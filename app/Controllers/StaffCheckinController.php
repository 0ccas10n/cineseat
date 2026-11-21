<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Audit\AuditActor;
use App\Services\Ticket\TicketCheckinService;
use Closure;
use LogicException;
use Throwable;

/** Trang quét vé và API check-in sau khi qua guard staff. */
final class StaffCheckinController
{
    /** @param Closure():TicketCheckinService $serviceFactory */
    public function __construct(
        private readonly AppContext $context,
        private readonly View $view,
        private readonly Closure $serviceFactory
    ) {
    }

    public function page(Request $request): Response
    {
        $headers = ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'];
        try {
            $session = $this->currentStaffSession();
            $csrf = $this->context->csrf;
            $body = $this->view->setLayout('main')->render('staff/checkin', [
                'page_title' => 'Check-in vé',
                'csrf_token' => $csrf->getOrCreateToken((int) $session['id']),
                'csrf_header' => $csrf->headerName(),
            ]);
        } catch (Throwable $failure) {
            error_log('[staff.checkin] unavailable: ' . $failure::class);
            $body = $this->view->setLayout('')->render('health/unavailable', [
                'page_title' => '503 — Service Unavailable',
            ]);
            return Response::serviceUnavailable($body, $headers);
        }

        return Response::ok($body, $headers);
    }

    public function checkIn(Request $request): Response
    {
        try {
            $userId = (int) $this->currentStaffSession()['user_id'];
            $actor = AuditActor::forRequest($request, $this->context->requestId(), 'staff', $userId);
            $token = $request->getPost('token');
            $result = ($this->serviceFactory)()->checkIn(is_string($token) ? $token : '', $userId, $actor);
            $status = match ($result['outcome']) {
                'checked_in' => 200,
                'already_checked_in', 'ticket_void' => 409,
                'not_in_window' => 422,
                'ticket_not_found' => 404,
            };
            $data = ['ok' => $status === 200, 'result' => $result['outcome']];
            if (isset($result['ticket'])) {
                $data['ticket'] = $result['ticket'];
            }
            return $this->json($status, $data);
        } catch (Throwable $failure) {
            error_log('[staff.checkin] unavailable: ' . $failure::class);
            return $this->json(503, ['ok' => false, 'result' => 'service_unavailable']);
        }
    }

    private function currentStaffSession(): array
    {
        $session = $this->context->currentSessionRow();
        if (!isset($session['user_id'])) {
            throw new LogicException('Guard staff chưa xác thực phiên làm việc.');
        }

        return $session;
    }

    private function json(int $status, array $data): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );
    }
}
