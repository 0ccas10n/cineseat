<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\PriceRuleCreateRequest;
use App\Http\Requests\Admin\PriceRuleListRequest;
use App\Http\Requests\Admin\PriceRuleTargetRequest;
use App\Services\Admin\AdminCatalogException;
use App\Services\Admin\AdminPriceRuleService;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;

/** JSON của trang "Giá vé": liệt kê theo rạp, tạo, ngừng. */
final class PriceRuleController
{
    use FormatsAdminValues;
    use RespondsToCatalogAction;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(PriceRuleListRequest $request): Response
    {
        return $this->run('price-rules.index', function () use ($request): array {
            $service = new AdminPriceRuleService($this->connection);
            $options = $service->options();
            $cinemas = array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'name' => (string) $row['name'], 'timezone' => (string) $row['timezone'],
            ], $options['cinemas']);
            $chosen = $request->cinemaId() ?? ($cinemas[0]['id'] ?? null);
            if ($chosen !== null && !in_array($chosen, array_column($cinemas, 'id'), true)) {
                throw AdminCatalogException::of(AdminCatalogException::CINEMA_NOT_FOUND);
            }
            $result = $chosen === null ? ['items' => [], 'has_more' => false]
                : $service->list($chosen, $request->page(), $request->perPage());

            return [200, [
                'cinemas' => $cinemas,
                'cinema_id' => $chosen,
                'seat_types' => array_map(static fn (array $row): array => [
                    'id' => (int) $row['id'], 'name' => (string) $row['name'],
                ], $options['seat_types']),
                'formats' => $options['formats'],
                'items' => array_map($this->rule(...), $result['items']),
                'pagination' => [
                    'page' => $request->page(), 'per_page' => $request->perPage(), 'has_more' => $result['has_more'],
                ],
            ]];
        });
    }

    public function create(PriceRuleCreateRequest $request): Response
    {
        return $this->run('price-rules.create', fn (): array => [201, [
            'outcome' => 'created',
            'rule_id' => (new AdminPriceRuleService($this->connection))->create($request->rule()),
        ]]);
    }

    public function deactivate(PriceRuleTargetRequest $request): Response
    {
        return $this->run('price-rules.deactivate', function () use ($request): array {
            (new AdminPriceRuleService($this->connection))->deactivate($request->ruleId());

            return [200, ['outcome' => 'deactivated']];
        });
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function rule(array $row): array
    {
        // Cột TIME; giá trị không đúng dạng (rule hỏng) trả nguyên để người xem thấy.
        $clock = static fn (mixed $value): ?string => $value === null ? null
            : (preg_match('/\A(\d\d:\d\d):00\z/D', (string) $value, $parts) === 1 ? $parts[1] : (string) $value);

        return [
            'id' => (int) $row['id'],
            'seat_type' => ['id' => (int) $row['seat_type_id'], 'name' => (string) $row['seat_type_name']],
            'format' => (string) $row['format'],
            'valid_from' => $this->nullableUtcDateTime($row['valid_from']),
            'valid_until' => $this->nullableUtcDateTime($row['valid_until']),
            'weekday_mask' => $row['weekday_mask'] === null ? null : (int) $row['weekday_mask'],
            'local_start_time' => $clock($row['local_start_time']),
            'local_end_time' => $clock($row['local_end_time']),
            'price_vnd' => (int) $row['price_vnd'],
            'priority' => (int) $row['priority'],
            'is_active' => (bool) $row['is_active'],
        ];
    }
}
