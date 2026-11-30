<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Database\OwnedTransaction;
use App\Services\SeatAllocationQueries;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Giá vé của quản trị (M7 D14): liệt kê, tạo, ngừng; không sửa. Chỉ ảnh hưởng suất publish sau vì giá đã chốt
 * nằm trên `showtime_seats`.
 *
 * Không cho hai rule đang bật cùng rạp, loại ghế, định dạng và ưu tiên mà khoảng hiệu lực, thứ và khung giờ đều
 * giao nhau — đúng ca `PriceRuleService` báo `TIE`, kiểm bảo thủ theo từng chiều. Kiểm và ghi nằm trong một
 * transaction giữ khóa dòng rạp nên hai lần tạo đồng thời không cùng lọt.
 */
final class AdminPriceRuleService
{
    public const MIN_PRICE_VND = 1000;
    public const MAX_PRICE_VND = 10_000_000;
    public const MAX_PRIORITY = 1000;
    private const MAX_FORMAT_LENGTH = 20;
    private const EVERY_DAY = 127;
    private const DAY_SECONDS = 86400;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param array{cinema_id:int,seat_type_id:int,format:string,price_vnd:int,priority:int,weekday_mask:?int,
     *     valid_from:?string,valid_until:?string,local_start_time:?string,local_end_time:?string} $input
     *     `valid_*` là `Y-m-d\TH:i`, `local_*` là `H:i`, đều theo giờ rạp; null là không giới hạn
     * @return int id rule mới
     * @throws AdminCatalogException
     */
    public function create(array $input): int
    {
        $this->assertShape($input);

        return $this->write(function () use ($input): int {
            // Khóa dòng rạp trước mọi câu đọc rule: lần tạo sau chỉ đọc khi lần trước đã commit.
            $cinema = $this->connection->table('cinemas')->where('id', $input['cinema_id'])->lockForUpdate()
                ->first(['id', 'timezone']);
            if ($cinema === null) {
                throw AdminCatalogException::of(AdminCatalogException::CINEMA_NOT_FOUND);
            }
            $seatType = $this->connection->table('seat_types')->where('id', $input['seat_type_id'])
                ->where('is_active', 1)->exists();
            if (!$seatType) {
                throw AdminCatalogException::of(AdminCatalogException::SEAT_TYPE_NOT_FOUND);
            }
            $zone = new DateTimeZone((string) $cinema->timezone);
            $row = [
                'cinema_id' => $input['cinema_id'],
                'seat_type_id' => $input['seat_type_id'],
                'format' => $input['format'],
                'valid_from' => $this->utc($input['valid_from'], $zone),
                'valid_until' => $this->utc($input['valid_until'], $zone),
                'weekday_mask' => $input['weekday_mask'],
                'local_start_time' => $input['local_start_time'] === null ? null : $input['local_start_time'] . ':00',
                'local_end_time' => $input['local_end_time'] === null ? null : $input['local_end_time'] . ':00',
                'price_vnd' => $input['price_vnd'],
                'priority' => $input['priority'],
                'is_active' => 1,
            ];
            // Cùng độ rộng `Y-m-d H:i:s.uuuuuu` nên so chuỗi là so thời gian.
            if ($row['valid_from'] !== null && $row['valid_until'] !== null
                && $row['valid_from'] >= $row['valid_until']) {
                throw AdminCatalogException::of(AdminCatalogException::INVALID_VALIDITY);
            }
            $others = $this->connection->table('price_rules')
                ->where('cinema_id', $row['cinema_id'])->where('seat_type_id', $row['seat_type_id'])
                ->where('priority', $row['priority'])->where('is_active', 1)
                ->get(['format', 'valid_from', 'valid_until', 'weekday_mask', 'local_start_time', 'local_end_time']);
            foreach ($others as $other) {
                // Định dạng so đúng hoa thường như khi chốt giá, không theo collation của cột.
                if ($other->format === $row['format'] && $this->overlaps($row, (array) $other)) {
                    throw AdminCatalogException::of(AdminCatalogException::PRICE_RULE_OVERLAP);
                }
            }
            $now = (new SeatAllocationQueries($this->connection))->dbNow();

            return (int) $this->connection->table('price_rules')
                ->insertGetId($row + ['created_at' => $now, 'updated_at' => $now]);
        });
    }

    /** Ngừng một rule; rule đã ngừng thì không đổi gì. @throws AdminCatalogException */
    public function deactivate(int $id): void
    {
        $this->write(function () use ($id): int {
            $rule = $this->connection->table('price_rules')->where('id', $id)->lockForUpdate()->first(['is_active']);
            if ($rule === null) {
                throw AdminCatalogException::of(AdminCatalogException::PRICE_RULE_NOT_FOUND);
            }
            if ((int) $rule->is_active === 1) {
                $this->connection->table('price_rules')->where('id', $id)->update([
                    'is_active' => 0, 'updated_at' => (new SeatAllocationQueries($this->connection))->dbNow(),
                ]);
            }

            return $id;
        });
    }

    /** @return array{items:list<array<string,mixed>>,has_more:bool} hàng DB thô, rule đang bật trước, mới trước */
    public function list(int $cinemaId, int $page, int $perPage): array
    {
        $rows = OwnedTransaction::read(fn (): array => $this->connection->table('price_rules as r')
            ->join('seat_types as t', 't.id', '=', 'r.seat_type_id')
            ->where('r.cinema_id', $cinemaId)
            ->orderByDesc('r.is_active')->orderByDesc('r.id')
            ->offset(($page - 1) * $perPage)->limit($perPage + 1)
            ->get(['r.id', 'r.seat_type_id', 't.name as seat_type_name', 'r.format', 'r.valid_from', 'r.valid_until',
                'r.weekday_mask', 'r.local_start_time', 'r.local_end_time', 'r.price_vnd', 'r.priority',
                'r.is_active'])
            ->map(static fn (object $row): array => (array) $row)->all());

        return ['items' => array_slice($rows, 0, $perPage), 'has_more' => count($rows) > $perPage];
    }

    /**
     * Lựa chọn cho form tạo.
     *
     * @return array{cinemas:list<array<string,mixed>>,seat_types:list<array<string,mixed>>,formats:list<string>}
     */
    public function options(): array
    {
        return OwnedTransaction::read(function (): array {
            $rows = static fn ($query): array => $query->map(static fn (object $row): array => (array) $row)->all();
            // Định dạng là chuỗi tự do: gợi ý những giá trị suất chiếu và giá đang dùng.
            $formats = $this->connection->table('showtimes')->distinct()->pluck('format')
                ->merge($this->connection->table('price_rules')->distinct()->pluck('format'))
                ->unique()->sort()->values()->all();

            return [
                'cinemas' => $rows($this->connection->table('cinemas')->orderBy('id')
                    ->get(['id', 'name', 'timezone'])),
                'seat_types' => $rows($this->connection->table('seat_types')->where('is_active', 1)->orderBy('id')
                    ->get(['id', 'name'])),
                'formats' => $formats,
            ];
        });
    }

    /** Kiểm mọi điều không cần DB, theo hợp đồng cấu hình hợp lệ của `PriceRuleService`. */
    private function assertShape(array $input): void
    {
        if ($input['price_vnd'] < self::MIN_PRICE_VND || $input['price_vnd'] > self::MAX_PRICE_VND) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_PRICE);
        }
        if ($input['priority'] < 0 || $input['priority'] > self::MAX_PRIORITY) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_PRIORITY);
        }
        $mask = $input['weekday_mask'];
        // 0 là rule không khớp ngày nào: hợp lệ với resolver nhưng vô nghĩa khi tạo.
        if ($mask !== null && ($mask < 1 || $mask > self::EVERY_DAY)) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_WEEKDAYS);
        }
        $format = $input['format'];
        if (!mb_check_encoding($format, 'UTF-8') || $format === '' || $format !== trim($format)
            || mb_strlen($format, 'UTF-8') > self::MAX_FORMAT_LENGTH
            || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $format) !== 0) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_FORMAT);
        }
        [$start, $end] = [$input['local_start_time'], $input['local_end_time']];
        if ($start === null && $end === null) {
            return;
        }
        $clock = '/\A([01]\d|2[0-3]):[0-5]\d\z/D';
        if ($start === null || $end === null || preg_match($clock, $start) !== 1 || preg_match($clock, $end) !== 1
            || $start === $end) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_TIME_WINDOW);
        }
    }

    /** Giờ rạp `Y-m-d\TH:i` → UTC theo dạng cột; giờ không tồn tại ở múi giờ đó bị từ chối. */
    private function utc(?string $local, DateTimeZone $zone): ?string
    {
        if ($local === null) {
            return null;
        }
        // Năm 2000–2999: đổi múi giờ không đẩy ra ngoài miền DATETIME.
        $moment = preg_match('/\A2\d{3}-\d\d-\d\dT\d\d:\d\d\z/D', $local) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, $zone) : false;
        if ($moment === false || $moment->format('Y-m-d\TH:i') !== $local) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_VALIDITY);
        }

        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private function overlaps(array $a, array $b): bool
    {
        // Hiệu lực nửa mở `[from, until)`, null là không giới hạn.
        $startsBeforeEnd = static fn (?string $from, ?string $until): bool => $from === null || $until === null
            || $from < $until;
        if (!$startsBeforeEnd($a['valid_from'], $b['valid_until'])
            || !$startsBeforeEnd($b['valid_from'], $a['valid_until'])) {
            return false;
        }
        if (((int) ($a['weekday_mask'] ?? self::EVERY_DAY) & (int) ($b['weekday_mask'] ?? self::EVERY_DAY)) === 0) {
            return false;
        }
        foreach ($this->ranges($a) as [$fromA, $toA]) {
            foreach ($this->ranges($b) as [$fromB, $toB]) {
                if ($fromA < $toB && $fromB < $toA) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Khung giờ thành các đoạn nửa mở trong ngày, tính bằng giây; khung qua nửa đêm gồm hai đoạn của cùng ngày.
     * Rule cũ thiếu một đầu giờ (cấu hình hỏng) tính là cả ngày.
     *
     * @param array<string,mixed> $rule
     * @return list<array{0:int,1:int}>
     */
    private function ranges(array $rule): array
    {
        if ($rule['local_start_time'] === null || $rule['local_end_time'] === null) {
            return [[0, self::DAY_SECONDS]];
        }
        $seconds = static function (string $clock): int {
            [$hours, $minutes, $rest] = explode(':', $clock);

            return (int) $hours * 3600 + (int) $minutes * 60 + (int) $rest;
        };
        $start = $seconds((string) $rule['local_start_time']);
        $end = $seconds((string) $rule['local_end_time']);

        return $start < $end ? [[$start, $end]] : [[$start, self::DAY_SECONDS], [0, $end]];
    }

    /**
     * Một transaction READ COMMITTED; lỗi trước COMMIT thì rollback, lỗi ở COMMIT thì chưa biết đã lưu.
     *
     * @param callable():int $work
     */
    private function write(callable $work): int
    {
        $pdo = OwnedTransaction::begin($this->connection);
        try {
            $result = $work();
        } catch (Throwable $e) {
            $e = OwnedTransaction::driverError($e);
            OwnedTransaction::rollBack($this->connection, $pdo);
            throw $e;
        }
        try {
            OwnedTransaction::commit($this->connection, $pdo);
        } catch (Throwable) {
            throw AdminCatalogException::of(AdminCatalogException::COMMIT_UNKNOWN);
        }

        return $result;
    }
}
