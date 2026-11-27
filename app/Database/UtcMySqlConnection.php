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
    /**
     * Connection mượn PDO đang mở transaction của code cũ (`PdoConnection::borrow`): bộ đếm khác 0 nên mất
     * kết nối ném đúng lỗi driver, Laravel không nối lại hay chạy lại câu lệnh. Không commit/rollback qua
     * connection này.
     */
    public function adoptOpenTransaction(): void
    {
        $this->transactions = 1;
    }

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
