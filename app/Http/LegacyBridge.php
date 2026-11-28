<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\AppContext;
use App\Core\Database;
use App\Support\ExceptionSummary;
use App\Core\Request as LegacyRequest;
use App\Core\Response as LegacyResponse;
use App\Core\Router;
use Illuminate\Http\Request;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class LegacyBridge
{
    // Body 503 chung cho bridge, handler Laravel và guard của public/index.php.
    public const UNAVAILABLE_HTML = '<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8">'
        . '<title>503 — Service Unavailable</title></head><body>'
        . '<h1>503</h1><p>Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.</p>'
        . '</body></html>';

    public const LEGACY_RESPONSE_ATTRIBUTE = '_legacy_response';

    public function handle(Request $request): Response
    {
        // Handler cũ có thể đặt status qua SAPI. Đặt lại cho mỗi request trong cùng tiến trình.
        http_response_code(200);

        $legacyRequest = self::toLegacyRequest($request);
        $root = dirname(__DIR__, 2);
        $appConfig = require $root . '/config/cinema/app.php';
        $context = new AppContext($appConfig, app(Database::class));
        $router = new Router();
        $registerRoutes = require $root . '/routes/legacy.php';

        try {
            $registerRoutes($router, $context);
        } catch (Throwable $e) {
            // Ngoại lệ cấu hình có thể chứa bí mật, chỉ ghi tên class.
            error_log('[boot] payment configuration invalid: ' . get_class($e));
            return new Response(self::UNAVAILABLE_HTML, 503, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        try {
            $result = $router->dispatch($legacyRequest);
            $legacyStatus = http_response_code() ?: 200;
        } catch (PDOException $e) {
            error_log('[auth] storage failure: ' . ExceptionSummary::of($e));
            $result = LegacyResponse::serviceUnavailable(self::UNAVAILABLE_HTML);
            $legacyStatus = 503;
        }

        if ($result instanceof LegacyResponse) {
            // Header gốc trước khi Symfony chuẩn hóa (Cache-Control, Date); test chuyển đổi đọc lại.
            // shortcut: hook chỉ phục vụ tests/Support/LegacyHttpDispatch, xóa cùng bridge ở P11.
            $request->attributes->set(self::LEGACY_RESPONSE_ATTRIBUTE, $result);
        }

        return self::toResponse($result, $legacyStatus);
    }

    public static function toLegacyRequest(Request $request): LegacyRequest
    {
        $method = $request->getRealMethod();
        $contentType = (string) $request->server('CONTENT_TYPE', '');
        $mime = strtolower($contentType);
        $isForm = str_starts_with($mime, 'application/x-www-form-urlencoded')
            || str_starts_with($mime, 'multipart/form-data');
        $attributes = ['__contentType' => $contentType];
        $body = $request->getContent();
        if ($body !== '') {
            $attributes['__rawBody'] = $body;
        }

        // Bỏ qua giá trị override của Laravel và giữ ngữ nghĩa của $_POST cũ.
        return new LegacyRequest(
            $method,
            explode('?', (string) $request->server('REQUEST_URI', '/'), 2)[0],
            $request->query->all(),
            $method === 'POST' && $isForm ? $request->request->all() : [],
            $request->server->all(),
            $request->cookies->all(),
            $attributes
        );
    }

    public static function toResponse(mixed $result, int $legacyStatus): Response
    {
        if ($result instanceof LegacyResponse) {
            $headers = $result->getHeaders();
            // Bỏ header SAPI trùng tên để giữ cách ghi đè của front controller cũ.
            foreach (array_keys($headers) as $name) {
                header_remove($name);
            }

            return new Response($result->getBody(), $result->getStatus(), $headers);
        }

        return new Response(is_string($result) ? $result : '', $legacyStatus);
    }
}
