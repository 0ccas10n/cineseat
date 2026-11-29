<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `StartSession` lưu URL đầy đủ của trang GET vào phiên. URL cổng thanh toán đưa khách về mang chữ ký và mã giao
 * dịch, nên query của trang này chỉ giữ các tham số trang đọc. Nằm trong nhóm `web` để áp cả cho biến thể
 * path (`/` cuối, mã hóa) bị `ExactPath` từ chối.
 */
final class HideGatewayReturnQuery
{
    private const KEPT = ['provider' => true, 'code' => true, 'booking' => true];

    public function handle(Request $request, Closure $next): Response
    {
        // Cắt `/` sau khi giải mã: `return%2F` cũng là biến thể của trang này.
        if (trim($request->decodedPath(), '/') === 'payments/return') {
            $kept = array_intersect_key($request->query->all(), self::KEPT);
            // payOS nối `code` của riêng nó cạnh mã đơn ở `booking`.
            if (($kept['provider'] ?? null) === 'payos' && isset($kept['booking'])) {
                unset($kept['code']);
            }
            // Cả query bag (trang lỗi debug hiển thị) lẫn chuỗi query (URL lưu vào phiên).
            $request->query->replace($kept);
            $request->server->set('QUERY_STRING', http_build_query($kept));
        }

        return $next($request);
    }
}
