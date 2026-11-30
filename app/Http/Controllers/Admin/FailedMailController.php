<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\FailedMailRetryRequest;
use App\Http\Requests\Admin\PaginationRequest;
use App\Services\Admin\FailedMailService;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;

/** JSON của trang "Mail lỗi": liệt kê và gửi lại. */
final class FailedMailController
{
    use FormatsAdminValues;
    use RespondsToAdminAction;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function index(PaginationRequest $request): Response
    {
        return $this->run('failed-mails.index', function () use ($request): array {
            $result = (new FailedMailService($this->connection))->page($request->page(), $request->perPage());

            return [200, [
                'items' => array_map(fn (array $item): array => array_replace($item, [
                    'failed_at' => $this->utcDateTime($item['failed_at']),
                ]), $result['items']),
                'pagination' => [
                    'page' => $request->page(), 'per_page' => $request->perPage(), 'has_more' => $result['has_more'],
                ],
            ]];
        });
    }

    public function retry(FailedMailRetryRequest $request): Response
    {
        return $this->run('failed-mails.retry', function () use ($request): array {
            (new FailedMailService($this->connection))->retry($request->failedUuid());

            return [200, ['outcome' => 'retried']];
        });
    }
}
