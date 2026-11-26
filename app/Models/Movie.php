<?php

// Model Eloquent cho bảng movies.
// Model PDO tương ứng: App\Legacy\Models\Movie.

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Movie extends Model
{
    protected function casts(): array
    {
        return [
            'metadata_synced_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function showtimes(): HasMany
    {
        return $this->hasMany(Showtime::class);
    }

    public function genres(): BelongsToMany
    {
        return $this->belongsToMany(Genre::class, 'movie_genres')
            ->using(UtcPivot::class)
            ->withPivot('created_at');
    }
}
