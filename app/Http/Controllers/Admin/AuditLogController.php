<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\AuditLogListRequest;
use App\Services\Admin\AuditLogQueries;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;

/** JSON của trang "Nhật ký": chỉ đọc. */
final class AuditLogController
{
    use FormatsAdminValues;
    use RespondsToAdminAction;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(AuditLogListRequest $request): Response
    {
        return $this->run('audit-logs.index', function () use ($request): array {
            $result = (new AuditLogQueries($this->connection))->page($request->entityType(), $request->entityId(),
                $request->page(), $request->perPage());
            $json = static fn (mixed $value): mixed => $value === null
                ? null : json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);

            return [200, [
                'items' => array_map(fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'action' => (string) $row['action'],
                    'entity_type' => (string) $row['entity_type'],
                    'entity_id' => (int) $row['entity_id'],
                    'actor_kind' => (string) $row['actor_kind'],
                    'actor_user_id' => $row['actor_user_id'] === null ? null : (int) $row['actor_user_id'],
                    'before' => $json($row['before_safe']),
                    'after' => $json($row['after_safe']),
                    'created_at' => $this->utcDateTime($row['created_at']),
                ], $result['items']),
                'pagination' => [
                    'page' => $request->page(), 'per_page' => $request->perPage(), 'has_more' => $result['has_more'],
                ],
            ]];
        });
    }
}
