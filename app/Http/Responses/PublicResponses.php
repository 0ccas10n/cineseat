<?php

// Phản hồi dùng chung của các trang và API công khai, giữ đúng header và body của route cũ.

declare(strict_types=1);

namespace App\Http\Responses;

use App\Support\ExceptionSummary;
use Illuminate\Http\Response;
use PDOException;
use Throwable;

final class PublicResponses
{
    /** @param array<string,mixed> $data */
    public static function html(string $view, array $data, int $status = 200): Response
    {
        return new Response(view($view, $data)->render(), $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** Fragment 404 không layout. */
    public static function notFound(): Response
    {
        return self::html('errors.not-found', [], 404);
    }

    /**
     * Cờ encode do từng route quyết định để body giống route cũ từng byte.
     *
     * @param array<string,mixed> $payload
     */
    public static function json(array $payload, int $status, int $flags): Response
    {
        return new Response(
            json_encode($payload, $flags | JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8']
        );
    }

    /** Lỗi JSON: `error` là mã ngắn cho JS, không kèm chi tiết DB hay exception. */
    public static function jsonError(int $status, string $code): Response
    {
        return self::json(['ok' => false, 'error' => $code], $status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Trang 503 khi truy vấn dữ liệu lỗi; log chỉ ghi tóm tắt đã che. */
    public static function unavailable(string $tag, Throwable $error): Response
    {
        self::log($tag, $error);

        return self::html('health.unavailable', ['page_title' => '503 — Service Unavailable'], 503);
    }

    public static function log(string $tag, Throwable $error): void
    {
        $kind = $error instanceof PDOException ? 'DB failure' : 'unexpected failure';
        error_log("[{$tag}] {$kind}: " . ExceptionSummary::of($error));
    }
}
