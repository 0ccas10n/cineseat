<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

abstract class Model extends EloquentModel
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    protected function asDateTime($value)
    {
        if (
            is_string($value)
            && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{6})?\z/', $value, $parts) === 1
        ) {
            $format = isset($parts[1]) ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
            $date = Date::createFromFormat($format, $value, 'UTC');
            if (!$date || $date->format($format) !== $value) {
                throw new InvalidArgumentException("Chuỗi ngày giờ không hợp lệ: {$value}");
            }

            return $date->utc();
        }

        if ($value instanceof DateTimeInterface) {
            return Date::instance($value)->utc();
        }

        return parent::asDateTime($value)->utc();
    }

    public function fromDateTime($value)
    {
        // Mốc Unix epoch bằng 0 vẫn là thời điểm hợp lệ cần định dạng theo UTC.
        return ($value === null || $value === '') ? $value : $this->asDateTime($value)->format($this->getDateFormat());
    }
}
