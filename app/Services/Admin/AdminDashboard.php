<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Database\OwnedTransaction;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentQueries;
use App\Services\SeatAllocationQueries;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use RuntimeException;

/**
 * Số liệu tổng quan (M7 D12). Theo một rạp và một ngày giờ rạp: tiền thu tính theo lúc hệ thống ghi nhận
 * (`captured_observed_at`, gồm cả khoản thu bù trừ), hoàn tiền tính theo giờ đã hoàn; yêu cầu chưa hoàn không
 * trừ. Review mở, lượt cần xử lý và mail lỗi là số hiện tại của toàn hệ thống.
 *
 * Cổng giả lập và sandbox vẫn tính.
 * shortcut: chưa có index theo các mốc thời gian, thêm khi dữ liệu lớn (cần migration).
 */
final class AdminDashboard
{
    public function __construct(
        private readonly Connection $connection,
        private readonly PaymentGatewayRegistry $registry
    ) {
    }

    /** @return list<array{id:int,name:string,timezone:string}> */
    public function cinemas(): array
    {
        return OwnedTransaction::read(fn (): array => $this->connection->table('cinemas')->orderBy('id')
            ->get(['id', 'name', 'timezone'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id, 'name' => (string) $row->name, 'timezone' => (string) $row->timezone,
            ])->all());
    }

    /** Ngày hiện tại ở múi giờ đó, theo đồng hồ DB. */
    public function today(string $timezone): string
    {
        $now = OwnedTransaction::read(fn (): string => (new SeatAllocationQueries($this->connection))->dbNow());

        return (new DateTimeImmutable($now, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
    }

    /**
     * @param string $date `Y-m-d` theo giờ rạp, caller đã kiểm
     * @return array{bookings_confirmed:int,tickets_sold:int,gross_captured_vnd:int,refunded_vnd:int,net_vnd:int,
     *     open_reviews:int,attention_attempts:int,failed_mails:int}
     * @throws RuntimeException rạp không tồn tại
     */
    public function summary(int $cinemaId, string $date): array
    {
        return OwnedTransaction::snapshot($this->connection, function () use ($cinemaId, $date): array {
            $timezone = $this->connection->table('cinemas')->where('id', $cinemaId)->value('timezone');
            if ($timezone === null) {
                throw new RuntimeException('Rạp không tồn tại.');
            }
            // Nửa mở [đầu ngày, đầu ngày kế) ở giờ rạp, đổi sang UTC như cột lưu.
            // Dựng riêng từng mốc đầu ngày: nơi đổi giờ đúng nửa đêm thì "đầu ngày + 1 ngày" không phải đầu ngày kế.
            $utc = new DateTimeZone('UTC');
            $zone = new DateTimeZone((string) $timezone);
            $next = (new DateTimeImmutable($date, $utc))->modify('+1 day')->format('Y-m-d');
            $day = array_map(static fn (string $one): string => (new DateTimeImmutable($one . ' 00:00:00', $zone))
                ->setTimezone($utc)->format('Y-m-d H:i:s.u'), [$date, $next]);
            $in = static fn (Builder $query, string $column): Builder => $query
                ->where($column, '>=', $day[0])->where($column, '<', $day[1]);

            $confirmed = $in($this->ofCinema('bookings as b', $cinemaId), 'b.confirmed_at')->count();
            $tickets = $in($this->ofCinema('tickets as b', $cinemaId), 'b.issued_at')
                ->where('b.state', '<>', 'void')->count();
            $gross = (int) $in($this->ofCinema('bookings as b', $cinemaId)
                ->join('payment_transactions as p', 'p.booking_id', '=', 'b.id'), 'p.captured_observed_at')
                ->sum('p.captured_amount_vnd');
            $refunded = (int) $in($this->ofCinema('bookings as b', $cinemaId)
                ->join('payment_transactions as p', 'p.booking_id', '=', 'b.id')
                ->join('refunds as f', 'f.transaction_id', '=', 'p.id'), 'f.provider_refunded_at')
                ->where('f.status', 'succeeded')->sum('f.amount_vnd');

            return [
                'bookings_confirmed' => $confirmed,
                'tickets_sold' => $tickets,
                'gross_captured_vnd' => $gross,
                'refunded_vnd' => $refunded,
                'net_vnd' => $gross - $refunded,
                'open_reviews' => $this->connection->table('payment_reviews')->where('status', '<>', 'resolved')->count(),
                'attention_attempts' => (new PaymentQueries($this->connection))->countAttentionAny(
                    (new SeatAllocationQueries($this->connection))->dbNow(),
                    60,
                    $this->registry->queryTargets()
                ),
                'failed_mails' => $this->connection->table('failed_jobs')->count(),
            ];
        });
    }

    /** Dòng của `$table` (bí danh `b`, có cột `showtime_id`) thuộc một rạp. */
    private function ofCinema(string $table, int $cinemaId): Builder
    {
        return $this->connection->table($table)
            ->join('showtimes as s', 's.id', '=', 'b.showtime_id')
            ->join('rooms as r', 'r.id', '=', 's.room_id')
            ->where('r.cinema_id', $cinemaId);
    }
}
