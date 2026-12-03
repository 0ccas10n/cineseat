<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * `?cinema_id=&date=Y-m-d` của trang tổng quan và lịch suất chiếu theo ngày; vắng thì controller chọn rạp đầu
 * và hôm nay ở rạp đó.
 */
final class DashboardRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $query = $this->query->all();
        $date = $query['date'] ?? null;
        if ($date !== null) {
            // Năm 2000–2999: ngoài miền đó mốc cuối ngày không còn so được với cột DATETIME.
            $parsed = is_string($date) && preg_match('/\A2\d{3}-\d\d-\d\d\z/D', $date) === 1
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC')) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException('date must be a calendar date.');
            }
        }

        return [
            'cinema_id' => isset($query['cinema_id']) ? $this->queryPositiveInt('cinema_id') : null,
            'date' => $date,
        ];
    }

    public function cinemaId(): ?int
    {
        return $this->parsed('cinema_id');
    }

    public function day(): ?string
    {
        return $this->parsed('date');
    }
}
