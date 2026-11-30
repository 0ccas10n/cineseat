<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\BookingDetailRequest;
use App\Http\Requests\Admin\BookingListRequest;
use App\Http\Responses\AdminResponses;
use App\Services\Admin\AdminBookingQueries;
use App\Support\ExceptionSummary;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;
use Throwable;

/**
 * JSON đọc của trang "Đơn đặt vé". Quyền do AdminGate kiểm; mọi response `no-store` vì chứa thông tin khách.
 */
final class BookingController
{
    use FormatsAdminValues;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(BookingListRequest $request): Response
    {
        try {
            $result = (new AdminBookingQueries($this->connection))
                ->search($request->filters(), $request->page(), $request->perPage());
            $items = array_map(fn (array $row): array => [
                'code' => (string) $row['public_code'],
                'status' => (string) $row['status'],
                'customer_name' => (string) $row['customer_name'],
                'customer_email' => (string) $row['customer_email'],
                'total_vnd' => (int) $row['total_vnd'],
                'seat_count' => $row['seat_count'],
                'showtime' => $this->showtime($row),
                'created_at' => $this->utcDateTime($row['created_at']),
            ], $result['items']);
        } catch (Throwable $e) {
            return $this->failure('index', $e);
        }

        return $this->respond(200, [
            'ok' => true,
            'items' => $items,
            'pagination' => [
                'page' => $request->page(), 'per_page' => $request->perPage(), 'has_more' => $result['has_more'],
            ],
        ]);
    }

    public function detail(BookingDetailRequest $request): Response
    {
        try {
            $detail = (new AdminBookingQueries($this->connection))->detail($request->code());
            if ($detail === null) {
                return $this->respond(404, ['ok' => false, 'error' => 'booking_not_found']);
            }
            $payload = $this->detailPayload($detail);
        } catch (Throwable $e) {
            return $this->failure('detail', $e);
        }

        return $this->respond(200, ['ok' => true] + $payload);
    }

    /**
     * @param array<string,mixed> $detail
     * @return array<string,mixed>
     */
    private function detailPayload(array $detail): array
    {
        $booking = $detail['booking'];
        $winning = (int) $booking['confirmed_payment_id'];

        return [
            'booking' => [
                'code' => (string) $booking['public_code'],
                'status' => (string) $booking['status'],
                'customer_name' => (string) $booking['customer_name'],
                'customer_email' => (string) $booking['customer_email'],
                'customer_phone' => $this->nullableString($booking['customer_phone']),
                'subtotal_vnd' => (int) $booking['subtotal_vnd'],
                'discount_vnd' => (int) $booking['discount_vnd'],
                'total_vnd' => (int) $booking['total_vnd'],
                'expires_at' => $this->utcDateTime($booking['expires_at']),
                'confirmed_at' => $this->nullableUtcDateTime($booking['confirmed_at']),
                'created_at' => $this->utcDateTime($booking['created_at']),
                'showtime' => $this->showtime($booking) + [
                    'room_name' => (string) $booking['room_name'],
                    'cinema_name' => (string) $booking['cinema_name'],
                ],
            ],
            'items' => array_map(static fn (array $item): array => [
                'seat_code' => (string) $item['seat_code_snapshot'],
                'seat_type' => (string) $item['seat_type_snapshot'],
                'ticket_type' => (string) $item['ticket_type_snapshot'],
                'unit_price_vnd' => (int) $item['unit_price_vnd'],
                'discount_vnd' => (int) $item['discount_vnd'],
                'final_price_vnd' => (int) $item['final_price_vnd'],
            ], $detail['items']),
            'concessions' => array_map(static fn (array $line): array => [
                'sku' => (string) $line['sku_snapshot'],
                'name' => (string) $line['name_snapshot'],
                'quantity' => (int) $line['quantity'],
                'unit_price_vnd' => (int) $line['unit_price_vnd'],
                'line_total_vnd' => (int) $line['line_total_vnd'],
            ], $detail['concessions']),
            'payments' => array_map(fn (array $payment): array => [
                'attempt_id' => (int) $payment['id'],
                'payment_code' => (string) $payment['public_code'],
                'provider' => (string) $payment['provider'],
                'status' => (string) $payment['status'],
                'reconciliation_state' => (string) $payment['reconciliation_state'],
                'amount_vnd' => (int) $payment['amount_vnd'],
                'captured_amount_vnd' => $payment['captured_amount_vnd'] === null
                    ? null : (int) $payment['captured_amount_vnd'],
                'winning' => (int) $payment['id'] === $winning,
                'provider_paid_at' => $this->nullableUtcDateTime($payment['provider_paid_at']),
                'created_at' => $this->utcDateTime($payment['created_at']),
            ], $detail['payments']),
            'tickets' => array_map(fn (array $ticket): array => [
                'code' => (string) $ticket['public_code'],
                'seat_code' => (string) $ticket['seat_code_snapshot'],
                'state' => (string) $ticket['state'],
                'issued_at' => $this->utcDateTime($ticket['issued_at']),
                'checked_in_at' => $this->nullableUtcDateTime($ticket['checked_in_at']),
            ], $detail['tickets']),
            'reviews' => array_map(fn (array $review): array => [
                'id' => (int) $review['id'],
                'attempt_id' => (int) $review['transaction_id'],
                'reason' => (string) $review['reason'],
                'status' => (string) $review['status'],
                'resolution_code' => $this->nullableString($review['resolution_code']),
                'resolved_at' => $this->nullableUtcDateTime($review['resolved_at']),
                'created_at' => $this->utcDateTime($review['created_at']),
            ], $detail['reviews']),
            'refunds' => array_map(fn (array $refund): array => [
                'code' => (string) $refund['public_code'],
                'attempt_id' => (int) $refund['transaction_id'],
                'amount_vnd' => (int) $refund['amount_vnd'],
                'status' => (string) $refund['status'],
                'refunded_at' => $this->nullableUtcDateTime($refund['provider_refunded_at']),
                'created_at' => $this->utcDateTime($refund['created_at']),
            ], $detail['refunds']),
            'audit' => array_map(fn (array $row): array => [
                'action' => (string) $row['action'],
                'entity_type' => (string) $row['entity_type'],
                'entity_id' => (int) $row['entity_id'],
                'actor_kind' => (string) $row['actor_kind'],
                'actor_user_id' => $row['actor_user_id'] === null ? null : (int) $row['actor_user_id'],
                'created_at' => $this->utcDateTime($row['created_at']),
            ], $detail['audit']),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int,movie_title:string,starts_at:string}
     */
    private function showtime(array $row): array
    {
        return [
            'id' => (int) $row['showtime_id'],
            'movie_title' => (string) $row['movie_title_snapshot'],
            'starts_at' => $this->utcDateTime($row['starts_at']),
        ];
    }

    /** @param array<string,mixed> $payload */
    private function respond(int $status, array $payload): Response
    {
        return AdminResponses::json($status, $payload)->header('Cache-Control', 'no-store');
    }

    private function failure(string $action, Throwable $e): Response
    {
        error_log("[admin.bookings.{$action}] failure: " . ExceptionSummary::of($e));

        return $this->respond(503, ['ok' => false, 'error' => 'service_unavailable']);
    }
}
