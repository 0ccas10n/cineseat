<?php

declare(strict_types=1);

namespace App\Database;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\MySqlConnection;

// Laravel định dạng binding bằng Y-m-d H:i:s theo múi giờ của giá trị,
// nên bỏ phần micro giây và không chuyển về UTC.
final class UtcMySqlConnection extends MySqlConnection
{
    public function prepareBindings(array $bindings): array
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = DateTimeImmutable::createFromInterface($value)
                    ->setTimezone(new DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s.u');
            }
        }

        return parent::prepareBindings($bindings);
    }
}
