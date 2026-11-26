<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcDatetimes;
use Illuminate\Database\Eloquent\Model as EloquentModel;

abstract class Model extends EloquentModel
{
    use UsesUtcDatetimes;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];
}
