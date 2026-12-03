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
    /** Suất đã/đang/sẽ chiếu thật (bỏ nháp và đã hủy). */
    private const RUNNING = ['open', 'closed', 'completed'];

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
     *     open_reviews:int,attention_attempts:int,failed_mails:int,showtimes_count:int,seats_capacity:int,seats_sold:int}
     * @throws RuntimeException rạp không tồn tại
     */
    public function summary(int $cinemaId, string $date): array
    {
        return OwnedTransaction::snapshot($this->connection, function () use ($cinemaId, $date): array {
            $day = $this->dayBounds($this->timezoneOf($cinemaId), $date);
            $in = static fn (Builder $query, string $column): Builder => $query
                ->where($column, '>=', $day[0])->where($column, '<', $day[1]);

            $confirmed = $in($this->ofCinema('bookings as b', $cinemaId), 'b.confirmed_at')->count();
            $money = $this->money($cinemaId, $day);
            // Suất bắt đầu trong ngày, chưa hủy; ghế bị khóa không tính vào sức chứa.
            $seats = $in($this->ofCinema('showtime_seats as b', $cinemaId), 's.starts_at')
                ->whereIn('s.status', self::RUNNING)
                ->selectRaw("COALESCE(SUM(b.status <> 'blocked'), 0) AS capacity,
                    COALESCE(SUM(b.status = 'sold'), 0) AS sold")->first();
            // Suất không có ghế nào vẫn là một suất.
            $showtimes = $in($this->connection->table('showtimes as s')
                ->join('rooms as r', 'r.id', '=', 's.room_id')->where('r.cinema_id', $cinemaId), 's.starts_at')
                ->whereIn('s.status', self::RUNNING)->count();

            return [
                'bookings_confirmed' => $confirmed,
                'tickets_sold' => $money['tickets_sold'],
                'gross_captured_vnd' => $money['gross'],
                'refunded_vnd' => $money['refunded'],
                'net_vnd' => $money['gross'] - $money['refunded'],
                'open_reviews' => $this->connection->table('payment_reviews')->where('status', '<>', 'resolved')->count(),
                'attention_attempts' => (new PaymentQueries($this->connection))->countAttentionAny(
                    (new SeatAllocationQueries($this->connection))->dbNow(),
                    60,
                    $this->registry->queryTargets()
                ),
                'failed_mails' => $this->connection->table('failed_jobs')->count(),
                'showtimes_count' => $showtimes,
                'seats_capacity' => (int) $seats->capacity,
                'seats_sold' => (int) $seats->sold,
            ];
        });
    }

    /**
     * Doanh thu thuần và vé bán của `$days` ngày giờ rạp kết thúc ở `$endDate`, cũ trước, ngày trống là 0.
     *
     * @return list<array{date:string,net_vnd:int,tickets_sold:int}>
     * @throws RuntimeException rạp không tồn tại
     */
    public function trend(int $cinemaId, string $endDate, int $days = 7): array
    {
        return OwnedTransaction::snapshot($this->connection, function () use ($cinemaId, $endDate, $days): array {
            $timezone = $this->timezoneOf($cinemaId);
            $end = new DateTimeImmutable($endDate, new DateTimeZone('UTC'));
            $rows = [];
            for ($back = $days - 1; $back >= 0; $back--) {
                $date = $end->modify('-' . $back . ' day')->format('Y-m-d');
                $money = $this->money($cinemaId, $this->dayBounds($timezone, $date));
                $rows[] = [
                    'date' => $date,
                    'net_vnd' => $money['gross'] - $money['refunded'],
                    'tickets_sold' => $money['tickets_sold'],
                ];
            }

            return $rows;
        });
    }

    private function timezoneOf(int $cinemaId): string
    {
        $timezone = $this->connection->table('cinemas')->where('id', $cinemaId)->value('timezone');
        if ($timezone === null) {
            throw new RuntimeException('Rạp không tồn tại.');
        }

        return (string) $timezone;
    }

    /**
     * Nửa mở [đầu ngày, đầu ngày kế) ở giờ rạp, đổi sang UTC như cột lưu.
     * Dựng riêng từng mốc đầu ngày: nơi đổi giờ đúng nửa đêm thì "đầu ngày + 1 ngày" không phải đầu ngày kế.
     *
     * @return array{0:string,1:string}
     */
    private function dayBounds(string $timezone, string $date): array
    {
        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone($timezone);
        $next = (new DateTimeImmutable($date, $utc))->modify('+1 day')->format('Y-m-d');

        return [
            (new DateTimeImmutable($date . ' 00:00:00', $zone))->setTimezone($utc)->format('Y-m-d H:i:s.u'),
            (new DateTimeImmutable($next . ' 00:00:00', $zone))->setTimezone($utc)->format('Y-m-d H:i:s.u'),
        ];
    }

    /**
     * @param array{0:string,1:string} $day
     * @return array{tickets_sold:int,gross:int,refunded:int}
     */
    private function money(int $cinemaId, array $day): array
    {
        $in = static fn (Builder $query, string $column): Builder => $query
            ->where($column, '>=', $day[0])->where($column, '<', $day[1]);

        return [
            'tickets_sold' => $in($this->ofCinema('tickets as b', $cinemaId), 'b.issued_at')
                ->where('b.state', '<>', 'void')->count(),
            'gross' => (int) $in($this->ofCinema('bookings as b', $cinemaId)
                ->join('payment_transactions as p', 'p.booking_id', '=', 'b.id'), 'p.captured_observed_at')
                ->sum('p.captured_amount_vnd'),
            'refunded' => (int) $in($this->ofCinema('bookings as b', $cinemaId)
                ->join('payment_transactions as p', 'p.booking_id', '=', 'b.id')
                ->join('refunds as f', 'f.transaction_id', '=', 'p.id'), 'f.provider_refunded_at')
                ->where('f.status', 'succeeded')->sum('f.amount_vnd'),
        ];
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
