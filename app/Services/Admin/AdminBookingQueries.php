<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Database\OwnedTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Đọc đơn đặt vé cho quản trị (M7 D13): lọc theo trạng thái, suất, và mã đơn hoặc email khớp nguyên chuỗi.
 *
 * Chi tiết không trả token truy cập đơn, mã QR, URL thanh toán, chứng từ hay nội dung audit: người chỉ có quyền
 * xem đơn không cần chúng. Cột được liệt kê tường minh để cột mới không tự lọt ra.
 */
final class AdminBookingQueries
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param array{status:?string,showtime_id:?int,q:?string} $filters
     * @return array{items:list<array<string,mixed>>,has_more:bool} hàng DB thô, mới trước
     */
    public function search(array $filters, int $page, int $perPage): array
    {
        return OwnedTransaction::snapshot($this->connection, function () use ($filters, $page, $perPage): array {
            $query = $this->connection->table('bookings as b')->join('showtimes as s', 's.id', '=', 'b.showtime_id')
                ->select(['b.id', 'b.public_code', 'b.status', 'b.customer_name', 'b.customer_email', 'b.total_vnd',
                    'b.created_at', 'b.showtime_id', 's.movie_title_snapshot', 's.starts_at']);
            if ($filters['status'] !== null) {
                $query->where('b.status', $filters['status']);
            }
            if ($filters['showtime_id'] !== null) {
                $query->where('b.showtime_id', $filters['showtime_id']);
            }
            if ($filters['q'] !== null) {
                // So bằng, không LIKE. Collation của cột bỏ qua dấu nên ép bản phân biệt dấu (vẫn không phân biệt
                // hoa thường): email khác dấu là email khác.
                $query->where(fn (Builder $one) => $one
                    ->whereRaw('b.public_code = ? COLLATE utf8mb4_0900_as_ci', [$filters['q']])
                    ->orWhereRaw('b.customer_email = ? COLLATE utf8mb4_0900_as_ci', [$filters['q']]));
            }
            $rows = $this->rows($query->orderByDesc('b.id')->offset(($page - 1) * $perPage)->limit($perPage + 1));
            $hasMore = count($rows) > $perPage;
            $rows = array_slice($rows, 0, $perPage);
            $seats = $this->connection->table('booking_items')->whereIn('booking_id', array_column($rows, 'id'))
                ->groupBy('booking_id')->selectRaw('booking_id, COUNT(*) AS seats')->pluck('seats', 'booking_id');
            foreach ($rows as &$row) {
                $row['seat_count'] = (int) ($seats[$row['id']] ?? 0);
            }

            return ['items' => $rows, 'has_more' => $hasMore];
        });
    }

    /** @return array<string,mixed>|null null khi không có đơn mã đó; giá trị thời gian là chuỗi DB UTC */
    public function detail(string $code): ?array
    {
        return OwnedTransaction::snapshot($this->connection, function () use ($code): ?array {
            $booking = $this->connection->table('bookings as b')
                ->join('showtimes as s', 's.id', '=', 'b.showtime_id')
                ->join('rooms as r', 'r.id', '=', 's.room_id')
                ->join('cinemas as c', 'c.id', '=', 'r.cinema_id')
                ->where('b.public_code', $code)
                ->first(['b.id', 'b.public_code', 'b.status', 'b.customer_name', 'b.customer_email',
                    'b.customer_phone', 'b.subtotal_vnd', 'b.discount_vnd', 'b.total_vnd', 'b.confirmed_payment_id',
                    'b.expires_at', 'b.confirmed_at', 'b.created_at', 'b.showtime_id', 's.movie_title_snapshot',
                    's.starts_at', 'r.name as room_name', 'c.name as cinema_name']);
            if ($booking === null) {
                return null;
            }
            $booking = (array) $booking;
            $id = (int) $booking['id'];

            $items = $this->of('booking_items', 'booking_id', [$id], ['seat_code_snapshot', 'seat_type_snapshot',
                'ticket_type_snapshot', 'unit_price_vnd', 'discount_vnd', 'final_price_vnd']);
            $concessions = $this->of('booking_concessions', 'booking_id', [$id], ['sku_snapshot', 'name_snapshot',
                'quantity', 'unit_price_vnd', 'line_total_vnd']);
            $payments = $this->of('payment_transactions', 'booking_id', [$id], ['id', 'public_code', 'provider',
                'status', 'reconciliation_state', 'amount_vnd', 'captured_amount_vnd', 'provider_paid_at',
                'created_at']);
            $tickets = $this->rows($this->connection->table('tickets as t')
                ->join('booking_items as i', 'i.id', '=', 't.booking_item_id')
                ->where('t.booking_id', $id)->orderBy('t.id')
                ->select(['t.id', 't.public_code', 'i.seat_code_snapshot', 't.state', 't.issued_at',
                    't.checked_in_at']));
            $attemptIds = array_column($payments, 'id');
            $reviews = $this->of('payment_reviews', 'transaction_id', $attemptIds, ['id', 'transaction_id', 'reason',
                'status', 'resolution_code', 'resolved_at', 'created_at']);
            $refunds = $this->of('refunds', 'transaction_id', $attemptIds, ['id', 'transaction_id', 'public_code',
                'amount_vnd', 'status', 'provider_refunded_at', 'created_at']);

            return [
                'booking' => $booking,
                'items' => $items,
                'concessions' => $concessions,
                'payments' => $payments,
                'tickets' => $tickets,
                'reviews' => $reviews,
                'refunds' => $refunds,
                'audit' => $this->audit([
                    'booking' => [$id],
                    'ticket' => array_column($tickets, 'id'),
                    'payment_transaction' => $attemptIds,
                    'payment_review' => array_column($reviews, 'id'),
                    'refund' => array_column($refunds, 'id'),
                ]),
            ];
        });
    }

    /**
     * @param list<int|string> $ids
     * @param list<string> $columns
     * @return list<array<string,mixed>>
     */
    private function of(string $table, string $key, array $ids, array $columns): array
    {
        return $this->rows($this->connection->table($table)->whereIn($key, $ids)->orderBy('id')->select($columns));
    }

    /**
     * @param array<string,list<int|string>> $entities entity_type → id
     * @return list<array<string,mixed>>
     */
    private function audit(array $entities): array
    {
        return $this->rows($this->connection->table('audit_logs')
            ->where(function (Builder $query) use ($entities): void {
                foreach ($entities as $type => $ids) {
                    $query->orWhere(fn (Builder $one) => $one->where('entity_type', $type)->whereIn('entity_id', $ids));
                }
            })
            ->orderBy('id')
            ->select(['action', 'entity_type', 'entity_id', 'actor_kind', 'actor_user_id', 'created_at']));
    }

    /** @return list<array<string,mixed>> */
    private function rows(Builder $query): array
    {
        return $query->get()->map(static fn (object $row): array => (array) $row)->all();
    }
}
