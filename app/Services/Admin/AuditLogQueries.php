<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Database\OwnedTransaction;
use Illuminate\Database\Connection;

/** Đọc `audit_logs` cho trang xem nhật ký. Nội dung đã được lọc khi ghi (`AuditLogger`); không trả IP. */
final class AuditLogQueries
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param ?string $entityType null là mọi loại
     * @param ?int $entityId chỉ có nghĩa khi có loại (index bắt đầu bằng loại)
     * @return array{items:list<array<string,mixed>>,has_more:bool} hàng DB thô, mới trước
     */
    public function page(?string $entityType, ?int $entityId, int $page, int $perPage): array
    {
        $rows = OwnedTransaction::read(function () use ($entityType, $entityId, $page, $perPage): array {
            $query = $this->connection->table('audit_logs');
            if ($entityType !== null) {
                $query->where('entity_type', $entityType);
                if ($entityId !== null) {
                    $query->where('entity_id', $entityId);
                }
            }

            return $query->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage + 1)
                ->get(['id', 'action', 'entity_type', 'entity_id', 'actor_kind', 'actor_user_id', 'before_safe',
                    'after_safe', 'created_at'])
                ->map(static fn (object $row): array => (array) $row)->all();
        });

        return ['items' => array_slice($rows, 0, $perPage), 'has_more' => count($rows) > $perPage];
    }
}
