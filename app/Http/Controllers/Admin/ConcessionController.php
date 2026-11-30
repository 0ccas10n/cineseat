<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\ConcessionCreateRequest;
use App\Http\Requests\Admin\ConcessionUpdateRequest;
use App\Http\Requests\Admin\PaginationRequest;
use App\Services\Admin\AdminConcessionService;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;

/** JSON của trang "Bắp nước": liệt kê (gồm dòng đã ngừng), tạo, sửa. */
final class ConcessionController
{
    use FormatsAdminValues;
    use RespondsToCatalogAction;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(PaginationRequest $request): Response
    {
        return $this->run('concessions.index', function () use ($request): array {
            $result = (new AdminConcessionService($this->connection))->list($request->page(), $request->perPage());

            return [200, [
                'items' => array_map(fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'sku' => (string) $row['sku'],
                    'name' => (string) $row['name'],
                    'price_vnd' => (int) $row['price_vnd'],
                    'is_active' => (bool) $row['is_active'],
                    'updated_at' => $this->nullableUtcDateTime($row['updated_at']),
                ], $result['items']),
                'pagination' => [
                    'page' => $request->page(), 'per_page' => $request->perPage(), 'has_more' => $result['has_more'],
                ],
            ]];
        });
    }

    public function create(ConcessionCreateRequest $request): Response
    {
        return $this->run('concessions.create', fn (): array => [201, [
            'outcome' => 'created',
            'concession_id' => (new AdminConcessionService($this->connection))
                ->create($request->sku(), $request->itemName(), $request->priceVnd()),
        ]]);
    }

    public function update(ConcessionUpdateRequest $request): Response
    {
        return $this->run('concessions.update', function () use ($request): array {
            $changed = (new AdminConcessionService($this->connection))->update($request->concessionId(),
                $request->itemName(), $request->priceVnd(), $request->active(), $request->expectedToken());

            return [200, ['outcome' => $changed ? 'updated' : 'unchanged']];
        });
    }
}
