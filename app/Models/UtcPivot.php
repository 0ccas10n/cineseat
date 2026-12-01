<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcDatetimes;
use Illuminate\Database\Eloquent\Relations\Pivot;

// Pivot mặc định bỏ qua App\Models\Model nên đọc theo giờ app và mất micro giây.
class UtcPivot extends Pivot
{
    use UsesUtcDatetimes;

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
        ];
    }

    public function getUpdatedAtColumn(): ?string
    {
        // AsPivot lấy tên cột từ model cha, nhưng hai bảng pivot không có updated_at.
        return self::UPDATED_AT;
    }
}
