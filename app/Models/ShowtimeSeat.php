<?php

// Model Eloquent cho bảng showtime_seats.
// Model PDO tương ứng: App\Legacy\Models\ShowtimeSeat.

declare(strict_types=1);

namespace App\Models;

use App\Enums\ShowtimeSeatStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class ShowtimeSeat extends Model
{
    // shortcut: getKey() luôn null nên is()/find()/modelKeys() không phân biệt dòng; cần identity theo khóa kép khi P7 dùng ShowtimeSeat ngoài query builder.
    protected $primaryKey = null;

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'price_vnd' => 'integer',
            'status' => ShowtimeSeatStatus::class,
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(Showtime::class);
    }

    public function seat(): BelongsTo
    {
        return $this->belongsTo(Seat::class);
    }

    public function seatType(): BelongsTo
    {
        return $this->belongsTo(SeatType::class);
    }

    public function hold(): BelongsTo
    {
        return $this->belongsTo(SeatHold::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function delete(): never
    {
        throw new LogicException('Không hỗ trợ xóa ghế của suất chiếu qua model.');
    }

    // Eloquent bỏ WHERE trên instance chưa lưu và không đồng bộ khóa gốc khi $extra đổi khóa.
    protected function incrementOrDecrement($column, $amount, $extra, $method): never
    {
        throw new LogicException('Dùng save() để đổi khóa hoặc giá ghế của suất chiếu.');
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): never
    {
        throw new LogicException('Dùng save() để đổi khóa hoặc giá ghế của suất chiếu.');
    }

    protected function setKeysForSaveQuery($query): Builder
    {
        return $this->setKeysForSelectQuery($query);
    }

    protected function setKeysForSelectQuery($query): Builder
    {
        // Dùng khóa gốc để vẫn tìm đúng dòng khi một phần khóa đã được gán lại.
        return $query->where('showtime_id', $this->getOriginal('showtime_id'))
            ->where('seat_id', $this->getOriginal('seat_id'));
    }
}
