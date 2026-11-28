<?php

// `GET /api/concessions`: danh mục đồ ăn công khai.

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Support\ExceptionSummary;
use App\Http\Responses\PublicResponses;
use App\Services\Catalog\PublicCatalogService;
use Illuminate\Http\Response;
use Throwable;

final class ConcessionController
{
    public function list(PublicCatalogService $catalog): Response
    {
        try {
            $rows = $catalog->activeConcessions();
        } catch (Throwable $e) {
            error_log('[concessions.list] unavailable: ' . ExceptionSummary::of($e));

            return PublicResponses::jsonError(503, 'service_unavailable');
        }

        // Không bật UNESCAPED_SLASHES: body của route này escape `/` từ trước, giữ nguyên từng byte.
        return PublicResponses::json([
            'ok' => true,
            'concessions' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'sku' => $row['sku'],
                'name' => $row['name'],
                'price_vnd' => $row['priceVnd'],
                'image_path' => $row['imagePath'],
            ], $rows),
        ], 200, JSON_UNESCAPED_UNICODE);
    }
}
