<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Câu truy vấn khóa/ghi của đơn đặt vé (`bookings`, dòng ghế, đồ ăn, attempt thanh toán) trên một connection.
 *
 * Thứ tự khóa: sau hàng `showtimes` và `seat_holds`; khóa mọi đơn (id tăng dần) → mọi attempt của các đơn
 * đó (id tăng dần, kể cả terminal) → ghế (`SeatAllocationQueries`). UPDATE luôn kèm điều kiện trạng thái cũ.
 */
final class BookingQueries
{
    private const COLUMNS = [
        'id', 'public_code', 'user_id', 'session_id', 'showtime_id', 'hold_id', 'customer_name', 'customer_email',
        'customer_phone', 'subtotal_vnd', 'discount_vnd', 'total_vnd', 'currency', 'status', 'expires_at',
        'confirmed_at', 'confirmed_payment_id', 'version', 'created_at', 'updated_at',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param array{publicCode:string,userId:?int,sessionId:int,showtimeId:int,holdId:int,customerName:string,
     *              customerEmail:string,customerPhone:?string,subtotalVnd:int,expiresAt:string,now:string} $row
     */
    public function insertPending(array $row): int
    {
        return (int) $this->connection->table('bookings')->insertGetId([
            'public_code' => $row['publicCode'],
            'user_id' => $row['userId'],
            'session_id' => $row['sessionId'],
            'showtime_id' => $row['showtimeId'],
            'hold_id' => $row['holdId'],
            'customer_name' => $row['customerName'],
            'customer_email' => $row['customerEmail'],
            'customer_phone' => $row['customerPhone'],
            'subtotal_vnd' => $row['subtotalVnd'],
            'discount_vnd' => 0,
            'total_vnd' => $row['subtotalVnd'],
            'status' => 'pending_payment',
            'expires_at' => $row['expiresAt'],
            'created_at' => $row['now'],
            'updated_at' => $row['now'],
        ]);
    }

    /** @return array<string,mixed>|null */
    public function find(int $bookingId): ?array
    {
        return self::row($this->bookings()->where('id', $bookingId)->first());
    }

    /** @return array<string,mixed>|null */
    public function findByCode(string $publicCode): ?array
    {
        return self::row($this->bookings()->where('public_code', $publicCode)->first());
    }

    /** @return array<string,mixed>|null */
    public function lockByCode(string $publicCode): ?array
    {
        return self::row($this->bookings()->where('public_code', $publicCode)->lockForUpdate()->first());
    }

    /** @return array<string,mixed>|null */
    public function lockById(int $bookingId): ?array
    {
        return self::row($this->bookings()->where('id', $bookingId)->lockForUpdate()->first());
    }

    /** `pending_payment` → `confirmed` kèm attempt thắng; trả số hàng đổi (0 hoặc 1). */
    public function confirmPending(int $bookingId, int $paymentId, string $now): int
    {
        return $this->connection->table('bookings')
            ->where('id', $bookingId)
            ->where('status', 'pending_payment')
            ->increment('version', 1, [
                'status' => 'confirmed',
                'confirmed_payment_id' => $paymentId,
                'confirmed_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /** @return array<string,mixed>|null */
    public function lockByHold(int $holdId): ?array
    {
        return self::row($this->bookings()->where('hold_id', $holdId)->lockForUpdate()->first());
    }

    /**
     * Suất đang có đơn `pending_payment` tới hạn — đọc không khóa, chỉ để CLI biết suất nào cần khóa;
     * việc thu hồi đọc lại dưới khóa suất.
     *
     * @return list<int>
     */
    public function showtimesWithDuePending(string $now, int $limit): array
    {
        return array_values(array_map(
            static fn (object $row): int => (int) $row->showtime_id,
            $this->connection->table('bookings')
                ->distinct()
                ->select('showtime_id')
                ->where('status', 'pending_payment')
                ->where('expires_at', '<=', $now)
                ->orderBy('showtime_id')
                ->limit($limit)
                ->get()
                ->all()
        ));
    }

    /** @return list<int> đơn `pending_payment` tới hạn của suất, đã khóa, id tăng dần */
    public function lockDuePendingIds(int $showtimeId, string $now): array
    {
        return array_values(array_map(
            static fn (object $row): int => (int) $row->id,
            $this->connection->table('bookings')
                ->select('id')
                ->where('showtime_id', $showtimeId)
                ->where('status', 'pending_payment')
                ->where('expires_at', '<=', $now)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->all()
        ));
    }

    /** Đổi trạng thái nếu đơn còn ở `$from`; trả số hàng đổi (0 hoặc 1). */
    public function markStatus(int $bookingId, string $from, string $to, string $now): int
    {
        return $this->connection->table('bookings')
            ->where('id', $bookingId)
            ->where('status', $from)
            ->increment('version', 1, ['status' => $to, 'updated_at' => $now]);
    }

    /**
     * Giá và nhãn ghế là snapshot từ inventory đã khóa, không tra layout hiện tại.
     *
     * @param list<array{seat_id:int,seat_code:string,seat_type:string,price_vnd:int}> $seats
     * @return int số dòng đã ghi
     */
    public function insertItems(int $bookingId, int $showtimeId, array $seats, string $now): int
    {
        if ($seats === []) {
            return 0;
        }
        $bindings = [];
        foreach ($seats as $seat) {
            array_push(
                $bindings,
                $bookingId,
                $showtimeId,
                $seat['seat_id'],
                $seat['seat_code'],
                $seat['seat_type'],
                $seat['price_vnd'],
                $seat['price_vnd'],
                $now,
                $now
            );
        }

        return $this->connection->affectingStatement(
            'INSERT INTO booking_items (booking_id, showtime_id, seat_id, seat_code_snapshot,
                                        seat_type_snapshot, unit_price_vnd, discount_vnd,
                                        final_price_vnd, created_at, updated_at)
             VALUES ' . implode(', ', array_fill(0, count($seats), '(?, ?, ?, ?, ?, ?, 0, ?, ?, ?)')),
            $bindings
        );
    }

    /** @return list<array{seatCode:string,seatType:string,priceVnd:int}> */
    public function itemsOf(int $bookingId): array
    {
        return array_values(array_map(static fn (object $row): array => [
            'seatCode' => (string) $row->seat_code_snapshot,
            'seatType' => (string) $row->seat_type_snapshot,
            'priceVnd' => (int) $row->final_price_vnd,
        ], $this->connection->table('booking_items')
            ->select(['seat_code_snapshot', 'seat_type_snapshot', 'final_price_vnd'])
            ->where('booking_id', $bookingId)
            ->orderBy('seat_id')
            ->get()
            ->all()));
    }

    /**
     * Khóa FOR SHARE để giá không đổi trong lúc tính tổng; không lọc `is_active` (service phân biệt id
     * thiếu/ngừng bán để trả lỗi đúng field).
     *
     * @param list<int> $ids
     * @return list<array{id:int,sku:string,name:string,priceVnd:int,isActive:bool}>
     */
    public function lockConcessions(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'sku' => (string) $row->sku,
            'name' => (string) $row->name,
            'priceVnd' => (int) $row->price_vnd,
            'isActive' => (bool) $row->is_active,
        ], $this->connection->table('concessions')
            ->select(['id', 'sku', 'name', 'price_vnd', 'is_active'])
            ->whereIn('id', $ids)
            ->lock('for share')
            ->get()
            ->all()));
    }

    /**
     * Snapshot sku/tên/giá tại lúc đặt; không tra lại danh mục hiện tại.
     *
     * @param list<array{concessionId:int,sku:string,name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}> $lines
     * @return int số dòng đã ghi
     */
    public function insertConcessions(int $bookingId, array $lines, string $now): int
    {
        if ($lines === []) {
            return 0;
        }
        $bindings = [];
        foreach ($lines as $line) {
            array_push(
                $bindings,
                $bookingId,
                $line['concessionId'],
                $line['sku'],
                $line['name'],
                $line['quantity'],
                $line['unitPriceVnd'],
                $line['lineTotalVnd'],
                $now,
                $now
            );
        }

        return $this->connection->affectingStatement(
            'INSERT INTO booking_concessions (booking_id, concession_id, sku_snapshot, name_snapshot,
                                              quantity, unit_price_vnd, line_total_vnd, created_at, updated_at)
             VALUES ' . implode(', ', array_fill(0, count($lines), '(?, ?, ?, ?, ?, ?, ?, ?, ?)')),
            $bindings
        );
    }

    /** @return list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}> */
    public function concessionsOf(int $bookingId): array
    {
        return array_values(array_map(static fn (object $row): array => [
            'name' => (string) $row->name_snapshot,
            'quantity' => (int) $row->quantity,
            'unitPriceVnd' => (int) $row->unit_price_vnd,
            'lineTotalVnd' => (int) $row->line_total_vnd,
        ], $this->connection->table('booking_concessions')
            ->select(['name_snapshot', 'quantity', 'unit_price_vnd', 'line_total_vnd'])
            ->where('booking_id', $bookingId)
            ->orderBy('id')
            ->get()
            ->all()));
    }

    /** @return array<string,mixed>|null thông tin liên hệ mặc định của người đặt */
    public function findContactDefaults(int $userId): ?array
    {
        return self::row($this->connection->table('users')
            ->select(['email', 'full_name', 'phone'])
            ->where('id', $userId)
            ->first());
    }

    /**
     * @param list<int> $bookingIds
     * @return list<array{id:int,status:string}> mọi attempt của các đơn, đã khóa, id tăng dần
     */
    public function lockAttempts(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }

        return array_values(array_map(
            static fn (object $row): array => ['id' => (int) $row->id, 'status' => (string) $row->status],
            $this->connection->table('payment_transactions')
                ->select(['id', 'booking_id', 'status'])
                ->whereIn('booking_id', $bookingIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->all()
        ));
    }

    /**
     * Đóng cục bộ attempt còn đang xử lý. Đóng cục bộ không chứng minh cổng chưa thu tiền, nên giữ lịch đối
     * soát mã cũ.
     *
     * @param list<int> $ids
     */
    public function closeAttempts(array $ids, string $now): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->connection->affectingStatement(
            // Attempt đang chờ người đối soát giữ nguyên trạng thái đó và không có lịch query. Lease còn hạn được
            // giữ: chỉ query đang chạy hoặc hết hạn mới nhả nó, để câu trả lời "đã thu" không bị bỏ. Cột `_by` gán
            // trước vì MySQL gán lần lượt và điều kiện của nó đọc `_until` cũ.
            "UPDATE payment_transactions SET status = 'expired', local_closed_at = COALESCE(local_closed_at, ?),
             next_reconcile_at = IF(reconciliation_state = 'manual_review', NULL, ?),
             reconciliation_state = IF(reconciliation_state = 'manual_review', 'manual_review', 'pending'),
             reconcile_locked_by = IF(reconcile_locked_until > ?, reconcile_locked_by, NULL),
             reconcile_locked_until = IF(reconcile_locked_until > ?, reconcile_locked_until, NULL),
             version = version + 1, updated_at = ? WHERE id IN ("
            . implode(', ', array_fill(0, count($ids), '?')) . ") AND status IN ('creating', 'pending', 'unknown')",
            [$now, $now, $now, $now, $now, ...$ids]
        );
    }

    private function bookings(): Builder
    {
        return $this->connection->table('bookings')->select(self::COLUMNS);
    }

    /** @return array<string,mixed>|null */
    private static function row(?object $row): ?array
    {
        return $row === null ? null : (array) $row;
    }
}
