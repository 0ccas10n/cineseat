<?php

// Phản hồi dùng chung của khu quản trị, giữ đúng status, header và body của route cũ.

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AdminResponses
{
    /** @param array<string,mixed> $data */
    public static function page(string $view, array $data, int $status = 200): Response
    {
        return new Response(view($view, $data)->render(), $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Trang có thao tác ghi: nhúng token CSRF của phiên để JS gửi qua header.
     * Phiên hỏng (token sai kiểu) ⇒ trang 503 như route cũ, log bằng `$failureLog`.
     *
     * @param array<string,mixed> $data
     */
    public static function writablePage(Request $request, string $view, array $data, string $failureLog): Response
    {
        $token = $request->session()->token();
        if (!is_string($token)) {
            error_log($failureLog);

            return self::unavailablePage();
        }

        return self::page($view, $data + ['csrf_token' => $token, 'csrf_header' => 'X-CSRF-Token']);
    }

    /** Fragment 404 không layout cho tham số trang sai. */
    public static function notFound(): Response
    {
        return self::page('errors.not-found', [], 404);
    }

    public static function unavailablePage(): Response
    {
        return self::page('health.unavailable', ['page_title' => '503 — Service Unavailable'], 503);
    }

    /** @param array<string,mixed> $payload */
    public static function json(int $status, array $payload): Response
    {
        return new Response(
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8']
        );
    }

    public static function jsonError(int $status, string $code): Response
    {
        return self::json($status, ['ok' => false, 'error' => $code]);
    }

    /** Guard chặn API: chỉ công khai mã lỗi cố định. */
    public static function guardJson(int $status, string $code): Response
    {
        return new Response(
            json_encode(['ok' => false, 'error' => $code], JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8']
        );
    }
}
