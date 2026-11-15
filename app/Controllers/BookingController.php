<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppContext;
use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Services\BookingException;
use App\Services\BookingService;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/** Owner và giá chỉ lấy từ session server và service; JSON không lộ id nội bộ. */
final class BookingController
{
    private const JSON = 'application/json; charset=utf-8';
    private const FORBIDDEN_FIELDS = [
        'price_vnd',
        'unit_price_vnd',
        'total_vnd',
        'subtotal_vnd',
        'discount_vnd',
        'seat_ids',
        'quantity',
        'user_id',
        'session_id',
        'status',
        'expires_at',
    ];

    public function __construct(
        private readonly AppContext $context,
        private readonly BookingService $bookings
    ) {
    }

    public function create(Request $request): Response
    {
        $post = $request->getPostParams();
        foreach (self::FORBIDDEN_FIELDS as $field) {
            if (array_key_exists($field, $post)) {
                return $this->error(400, 'forbidden_field', ['field' => $field]);
            }
        }
        $holdCode = $request->getPost('hold_code');
        if (!is_string($holdCode)) {
            return $this->error(422, 'invalid_request');
        }
        $session = $this->context->currentSessionRow();
        // shortcut: chỉ user đã đăng nhập, cần mở cho guest ở 8.2 (Q4)
        if ($session === null || $session['user_id'] === null) {
            return $this->error(401, 'login_required');
        }

        return $this->run('create', function () use ($session, $holdCode): Response {
            $view = $this->bookings->createFromHold((int) $session['id'], (int) $session['user_id'], $holdCode);
            return $this->json($view['outcome'] === BookingService::CREATED ? 201 : 200, [
                'ok' => true,
                'outcome' => $view['outcome'],
                'booking' => $this->bookingJson($view),
                'server_now' => $this->rfc3339($view['serverNow']),
            ]);
        });
    }

    public function current(Request $request): Response
    {
        $code = $request->getQuery('code');
        if (!is_string($code)) {
            return $this->error(422, 'invalid_request');
        }
        $session = $this->context->currentSessionRow();
        if ($session === null || $session['user_id'] === null) {
            return $this->error(401, 'login_required');
        }

        return $this->run('current', function () use ($session, $code): Response {
            $view = $this->bookings->current((int) $session['user_id'], $code);
            return $this->json(200, [
                'ok' => true,
                'booking' => $this->bookingJson($view),
                'server_now' => $this->rfc3339($view['serverNow']),
            ]);
        });
    }

    public function cancel(Request $request): Response
    {
        $code = $request->getPost('code');
        if (!is_string($code)) {
            return $this->error(422, 'invalid_request');
        }
        $session = $this->context->currentSessionRow();
        if ($session === null || $session['user_id'] === null) {
            return $this->error(401, 'login_required');
        }

        return $this->run('cancel', function () use ($session, $code): Response {
            $result = $this->bookings->cancelPending((int) $session['user_id'], $code);
            return $this->json(200, [
                'ok' => true,
                'outcome' => $result['outcome'],
                'booking' => ['code' => $result['code'], 'status' => $result['status']],
            ]);
        });
    }

    /** @param array<string,mixed> $extra */
    public function error(int $status, string $error, array $extra = []): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error] + $extra);
    }

    /** @param callable():Response $work */
    private function run(string $operation, callable $work): Response
    {
        try {
            return $work();
        } catch (BookingException $e) {
            return $this->bookingError($operation, $e);
        } catch (Throwable $e) {
            return $this->unavailable($operation, $e);
        }
    }

    private function bookingError(string $operation, BookingException $e): Response
    {
        return match ($e->reason()) {
            BookingException::HOLD_NOT_FOUND => $this->error(404, 'hold_not_found'),
            BookingException::BOOKING_NOT_FOUND => $this->error(404, 'booking_not_found'),
            BookingException::HOLD_EXPIRED => $this->error(410, 'hold_expired'),
            BookingException::BOOKING_EXPIRED => $this->error(410, 'booking_expired'),
            BookingException::HOLD_NOT_ACTIVE => $this->error(409, 'hold_not_active'),
            BookingException::SHOWTIME_NOT_ON_SALE => $this->error(409, 'showtime_not_on_sale'),
            BookingException::BOOKING_NOT_CANCELLABLE => $this->error(409, 'booking_not_cancellable'),
            BookingException::LOGIN_REQUIRED => $this->error(401, 'login_required'),
            BookingException::COMMIT_OUTCOME_UNKNOWN => $this->commitUnknown($operation, $e),
            default => $this->unavailable($operation, $e),
        };
    }

    private function commitUnknown(string $operation, BookingException $e): Response
    {
        error_log("[bookings.{$operation}] commit outcome unknown: " . ExceptionSummary::of($e));
        return $this->error(503, 'commit_outcome_unknown');
    }

    private function unavailable(string $operation, Throwable $e): Response
    {
        error_log("[bookings.{$operation}] unavailable: " . ExceptionSummary::of($e));
        return $this->error(503, 'service_unavailable');
    }

    /** @param array<string,mixed> $view */
    private function bookingJson(array $view): array
    {
        return [
            'code' => $view['code'],
            'status' => $view['status'],
            'expires_at' => $this->rfc3339($view['expiresAt']),
            'subtotal_vnd' => $view['subtotalVnd'],
            'discount_vnd' => $view['discountVnd'],
            'total_vnd' => $view['totalVnd'],
            'items' => array_map(static fn (array $item): array => [
                'seat_code' => $item['seatCode'],
                'seat_type' => $item['seatType'],
                'price_vnd' => $item['priceVnd'],
            ], $view['items']),
            'concessions' => [],
        ];
    }

    /** Đồng hồ DB luôn UTC; chỉ đổi biểu diễn, giữ đủ sáu chữ số microsecond. */
    private function rfc3339(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @param array<string,mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        return new Response($status, ['Content-Type' => self::JSON], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
