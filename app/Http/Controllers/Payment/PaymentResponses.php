<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Contracts\Payment\InvalidSignature;
use App\Contracts\Payment\UnsupportedProvider;
use App\Services\AttemptLimiter;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\TooManyRequestsException;
use App\Support\ExceptionSummary;
use Illuminate\Http\Request;
use App\Services\Crypto\TokenVault;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Services\Payment\PaymentReadService;
use App\Services\Payment\PaymentService;
use App\Services\VisitorService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/**
 * Dựng service và response dùng chung của route thanh toán. Cổng thanh toán, DB và khóa mã hóa chỉ được
 * dựng bên trong `try` của controller để lỗi cấu hình ra đúng 503 của route.
 */
trait PaymentResponses
{
    private function registry(): PaymentGatewayRegistry
    {
        return app(PaymentGatewayRegistry::class);
    }

    private function reads(): PaymentReadService
    {
        return new PaymentReadService(app('db')->connection(), $this->registry());
    }

    private function payments(): PaymentService
    {
        return new PaymentService(
            app('db')->connection(),
            $this->registry(),
            TokenVault::fromKeySpec((string) config('cinema.app.app_keys'))
        );
    }

    /**
     * Chủ sở hữu chỉ lấy từ phiên server.
     *
     * @return array{0:?int,1:int} userId, visitorId
     * @throws UnexpectedValueException phiên không có visitor còn hiệu lực
     */
    private function owner(): array
    {
        $visitor = app(VisitorService::class)->current();
        if ($visitor === null) {
            throw new UnexpectedValueException('no_session');
        }
        $userId = Auth::id();

        return [$userId === null ? null : (int) $userId, (int) $visitor->id];
    }

    /** @param callable():Response $work */
    private function read(callable $work): Response
    {
        try {
            return $work();
        } catch (UnexpectedValueException) {
            return $this->error(401, 'no_session');
        } catch (InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        } catch (InvalidSignature) {
            return $this->error(400, 'invalid_signature');
        } catch (UnsupportedProvider) {
            return $this->error(404, 'booking_not_found');
        } catch (PaymentException $e) {
            if ($e->reason() === PaymentException::BOOKING_NOT_FOUND) {
                return $this->error(404, 'booking_not_found');
            }

            return $this->unavailable($e);
        } catch (Throwable $e) {
            return $this->unavailable($e);
        }
    }

    /** Chỉ hai trang HTML đổi cách hiển thị lỗi; API tiếp tục giữ JSON. */
    private function pageResponse(Response $response): Response
    {
        $status = $response->getStatusCode();
        if ($status < 400) {
            return $response;
        }
        if ($status === 401) {
            return $this->htmlPage('payments.return', [
                'page_title' => '401 — Hết phiên làm việc',
                'status' => ['booking' => ['code' => '']],
                'provider' => '',
                'transfer' => '',
                'signed_in' => '',
                'showtime_id' => '',
                'csrf_token' => '',
                'message' => 'Bạn đã hết phiên làm việc. Vui lòng đăng nhập lại hoặc về trang chủ.',
            ], 401);
        }
        // Input/link lỗi dùng cùng một trang 404, không phân biệt đơn có tồn tại.
        if ($status >= 500) {
            return $this->htmlPage('health.unavailable', ['page_title' => '503 — Service Unavailable'], 503);
        }

        return $this->htmlPage('payments.not-found', ['page_title' => '404 — Không tìm thấy trang'], 404);
    }

    /** @param array<string,mixed> $data */
    private function htmlPage(string $view, array $data, int $status): Response
    {
        return new Response(view($view, $data)->render(), $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Thông báo bị từ chối trước khi xác thực được (sai chữ ký, body hỏng) được đếm theo IP và cổng (M8a D7):
     * vượt hạn mức thì trả 429 thay cho phản hồi thường của cổng. Lỗi bảng cache không chặn thông báo.
     *
     * @param callable():Response $respond phản hồi thường của cổng cho thông báo bị từ chối
     */
    private function rejectedNotification(Request $request, string $provider, callable $respond): Response
    {
        $ip = $request->server('REMOTE_ADDR');
        try {
            app(AttemptLimiter::class)->hit(
                'ipn_rejected',
                AttemptLimiter::canonicalizeIp(is_string($ip) ? $ip : null) ?? '',
                null,
                null,
                $provider
            );
        } catch (TooManyRequestsException $e) {
            return new Response(
                json_encode(['error' => 'too_many_requests', 'retry_after' => $e->retryAfter], JSON_THROW_ON_ERROR),
                429,
                [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Cache-Control' => 'no-store',
                    'Retry-After' => (string) $e->retryAfter,
                ]
            );
        } catch (ServiceUnavailableException $e) {
            error_log('[rate_limit] storage failure: ' . ExceptionSummary::of($e));
        }

        return $respond();
    }

    private function unavailable(Throwable $e): Response
    {
        error_log('[payments] unavailable: ' . ExceptionSummary::of($e));

        return $this->error(503, 'service_unavailable');
    }

    private function error(int $status, string $error): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error]);
    }

    /** @param array<string,mixed> $body */
    private function json(int $status, array $body): Response
    {
        return new Response(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $status, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
