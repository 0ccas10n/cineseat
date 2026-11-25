<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Legacy\Models\Concession;
use Throwable;

/** `GET /api/concessions` — danh mục đồ ăn công khai, không session/CSRF. */
final class ConcessionController
{
    private const JSON = 'application/json; charset=utf-8';

    public function __construct(private readonly Concession $concessions)
    {
    }

    public function list(Request $request): Response
    {
        try {
            $rows = $this->concessions->findActiveOrdered();
        } catch (Throwable $e) {
            error_log('[concessions.list] unavailable: ' . ExceptionSummary::of($e));
            return $this->json(503, ['ok' => false, 'error' => 'service_unavailable']);
        }

        return $this->json(200, [
            'ok' => true,
            'concessions' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'sku' => $row['sku'],
                'name' => $row['name'],
                'price_vnd' => $row['priceVnd'],
                'image_path' => $row['imagePath'],
            ], $rows),
        ]);
    }

    /** @param array<string,mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        return new Response($status, ['Content-Type' => self::JSON], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
